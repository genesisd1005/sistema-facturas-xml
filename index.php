<?php
declare(strict_types=1);

require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/src/FacturaProcessor.php';

use FacturacionB2B\FacturaProcessor;

function e(mixed $valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function buildQueryUrl(array $overrides = []): string
{
    $params = [
        'rif'    => $_GET['rif'] ?? '',
        'codigo' => $_GET['codigo'] ?? '',
        'limite' => $_GET['limite'] ?? '',
    ];
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    $clean = array_filter($params, static fn ($v) => $v !== '' && $v !== null);
    return 'index.php' . (!empty($clean) ? '?' . http_build_query($clean) : '');
}

$rutaXsd             = __DIR__ . '/schemas/factura.xsd';
$outputDir           = __DIR__ . '/output';
$uploadsDir          = __DIR__ . '/output/uploads';
$rifEmpresaReceptora = '';

$resultado             = null;
$archivoAnalizado      = '';
$facturasRegistradas   = [];
$resultadosPorCodigo   = [];
$resultadosPorProveedor = [];
$detalleSeleccionado   = null;
$dbActiva              = true;
$errorConexion         = '';

$filtroRif    = strtoupper(trim((string)($_GET['rif'] ?? '')));
$filtroCodigo = trim((string)($_GET['codigo'] ?? ''));
$limite       = max(1, (int)($_GET['limite'] ?? 20));

try {
    cargarEnv(__DIR__ . '/config/.env');
    $rifEmpresaReceptora = (string)($_ENV['RIF_EMPRESA_RECEPTORA'] ?? '');

    $pdo       = FacturaProcessor::crearConexionMySQL();
    $processor = new FacturaProcessor($pdo, $rutaXsd, $rifEmpresaReceptora);

    // 1. Descarga  de JSON estandarizado por clave compuesta (numero_factura + rif_proveedor)
    if (isset($_GET['descargar_json'], $_GET['rif_prov'])) {
        $numFactura = trim((string)$_GET['descargar_json']);
        $rifProv    = strtoupper(trim((string)$_GET['rif_prov']));

        if ($numFactura !== '' && $rifProv !== '') {
            if (!is_dir($outputDir)) {
                mkdir($outputDir, 0775, true);
            }
            $jsonExportado = $processor->exportarJsonFactura($numFactura, $rifProv, $outputDir);
            if ($jsonExportado !== null) {
                $nombreSeguro = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$numFactura}_{$rifProv}") . '.json';
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $nombreSeguro . '"');
                echo $jsonExportado;
                exit;
            }
        }
        http_response_code(404);
        exit('Factura no encontrada para exportación JSON.');
    }

    // 2. Procesamiento de archivo XML (Presets o Upload)
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $presets = [
            'valida'        => __DIR__ . '/data/factura_valida.xml',
            'firmada'       => __DIR__ . '/data/factura_valida_firmada.xml',
            'limite'        => __DIR__ . '/data/factura_limite.xml',
            'invalida'      => __DIR__ . '/data/factura_invalida.xml',
            'inconsistente' => __DIR__ . '/data/factura_inconsistente.xml',
            'xxe'           => __DIR__ . '/data/factura_xxe_invalida.xml',
        ];

        if (!empty($_POST['prueba_preset']) && isset($presets[(string)$_POST['prueba_preset']])) {
            $archivoAnalizado = $presets[(string)$_POST['prueba_preset']];
            $resultado = $processor->procesarArchivoXml($archivoAnalizado);
        } elseif (isset($_FILES['archivo_xml'])) {
            $file = $_FILES['archivo_xml'];
            if ((int)$file['error'] === UPLOAD_ERR_NO_FILE) {
                $resultado = [
                    'ok' => false,
                    'errores' => ['Seleccione un archivo XML antes de procesar.'],
                    'datos' => null,
                    'json_formateado' => null,
                ];
            } elseif ((int)$file['error'] !== UPLOAD_ERR_OK) {
                $resultado = [
                    'ok' => false,
                    'errores' => ['Error al subir el archivo XML al servidor.'],
                    'datos' => null,
                    'json_formateado' => null,
                ];
            } elseif ((int)$file['size'] <= 0 || (int)$file['size'] > 2097152) {
                $resultado = [
                    'ok' => false,
                    'errores' => ['El archivo debe pesar entre 1 byte y 2 MB.'],
                    'datos' => null,
                    'json_formateado' => null,
                ];
            } else {
                $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
                if ($ext !== 'xml') {
                    $resultado = [
                        'ok' => false,
                        'errores' => ['Solo se permiten archivos con extensión .xml.'],
                        'datos' => null,
                        'json_formateado' => null,
                    ];
                } else {
                    if (!is_dir($uploadsDir)) {
                        mkdir($uploadsDir, 0775, true);
                    }
                    $nombreSeguro = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$file['name']));
                    $destino = $uploadsDir . '/' . time() . '_' . bin2hex(random_bytes(4)) . '_' . $nombreSeguro;

                    if (move_uploaded_file($file['tmp_name'], $destino)) {
                        $archivoAnalizado = $nombreSeguro;
                        $resultado = $processor->procesarArchivoXml($destino);
                        // Si la factura NO fue valida, elimina el XML subido del servidor
                        if (empty($resultado['ok']) && is_file($destino)) {
                          unlink($destino);
                        }
                    } else {
                        $resultado = [
                            'ok' => false,
                            'errores' => ['No se pudo almacenar temporalmente el archivo subido.'],
                            'datos' => null,
                            'json_formateado' => null,
                        ];
                    }
                }
            }
        }
    }

    // 3. Consultas en MySQL (facturas_recibidas)
    $facturasRegistradas = $processor->listarFacturas($limite);

    if ($filtroCodigo !== '') {
        $resultadosPorCodigo = $processor->buscarPorCodigoOperacion($filtroCodigo);
    }

    if ($filtroRif !== '') {
        $resultadosPorProveedor = $processor->buscarPorProveedor($filtroRif);
    }

    // 4. Inspector de detalle documental (decodifica documento_json de la factura seleccionada)
    if (isset($_GET['ver_num'], $_GET['ver_rif'])) {
        $verNum = trim((string)$_GET['ver_num']);
        $verRif = strtoupper(trim((string)$_GET['ver_rif']));
        if ($verNum !== '' && $verRif !== '') {
            $jsonRaw = $processor->exportarJsonFactura($verNum, $verRif);
            if ($jsonRaw !== null) {
                $detalleSeleccionado = [
                    'numero_factura' => $verNum,
                    'rif_proveedor'  => $verRif,
                    'json_raw'       => $jsonRaw,
                    'documento'      => json_decode($jsonRaw, true, 512, JSON_THROW_ON_ERROR),
                ];
            }
        }
    }
} catch (Throwable $e) {
    $dbActiva = false;
    $errorConexion = $e->getMessage();
    $resultado = [
        'ok' => false,
        'errores' => ['Error del sistema: ' . $errorConexion],
        'datos' => null,
        'json_formateado' => null,
    ];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Recepción y Validación de Facturas Electrónicas B2B</title>
  <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
  <script id="tailwind-config">/** @type {import('tailwindcss').Config} */
globalThis.tailwind = globalThis.tailwind || {};
globalThis.tailwind.config = {
  darkMode: 'class',
  theme: {
    extend: {
      colors: {
        'success': '#146C2E',
        'on-success': '#FFFFFF',
        'success-container': '#DCFCE7',
        'on-success-container': '#0F5123',
        'warning': '#92400E',
        'on-warning': '#FFFFFF',
        'warning-container': '#FEF3C7',
        'on-warning-container': '#78350F',
        'light-primary': '#780026',
        'light-on-primary': '#FFFFFF',
        'light-primary-container': '#9F1239',
        'light-on-primary-container': '#FFADB6',
        'light-secondary': '#006A61',
        'light-on-secondary': '#FFFFFF',
        'light-secondary-container': '#86F2E4',
        'light-on-secondary-container': '#006F66',
        'light-tertiary': '#004231',
        'light-on-tertiary': '#FFFFFF',
        'light-tertiary-container': '#005C45',
        'light-on-tertiary-container': '#88D2B5',
        'light-error': '#BA1A1A',
        'light-on-error': '#FFFFFF',
        'light-error-container': '#FFDAD6',
        'light-on-error-container': '#93000A',
        'light-background': '#FCF9F9',
        'light-on-background': '#1B1B1C',
        'light-surface': '#FCF9F9',
        'light-surface-dim': '#DCD9D9',
        'light-surface-bright': '#FCF9F9',
        'light-surface-container-lowest': '#FFFFFF',
        'light-surface-container-low': '#F6F3F3',
        'light-surface-container': '#F0EDED',
        'light-surface-container-high': '#EAE7E7',
        'light-surface-container-highest': '#E4E2E2',
        'light-on-surface': '#1B1B1C',
        'light-surface-variant': '#FDDADC',
        'light-on-surface-variant': '#594143',
        'light-outline': '#8C7072',
        'light-outline-variant': '#E0BEC1',
        'light-inverse-surface': '#303031',
        'light-inverse-on-surface': '#F3F0F0',
        'light-inverse-primary': '#FFB2BA',
        'light-shadow': '#000000',
        'light-scrim': '#000000',
      },
      borderRadius: {
        'sm': '4px',
        'DEFAULT': '6px',
        'md': '8px',
        'lg': '12px',
        'full': '9999px',
      },
      spacing: {
        'gutter-xs': '4px',
        'gutter-sm': '8px',
        'gutter-md': '12px',
        'gutter-lg': '16px',
        'gutter-xl': '24px',
        'section': '32px',
        'page-margin': '24px',
      },
      fontFamily: {
        'display': ['"Manrope"', 'sans-serif'],
        'headline': ['"Manrope"', 'sans-serif'],
        'title': ['"Manrope"', 'sans-serif'],
        'body': ['"Geist"', 'sans-serif'],
        'label': ['"Geist"', 'sans-serif'],
        'mono': ['"Geist Mono"', 'monospace'],
      },
      fontSize: {
        'headline-lg': ['24px', { lineHeight: '32px', letterSpacing: '-0.25px', fontWeight: '700' }],
        'headline-md': ['20px', { lineHeight: '28px', letterSpacing: '-0.15px', fontWeight: '600' }],
        'title-md': ['16px', { lineHeight: '24px', letterSpacing: '0px', fontWeight: '600' }],
        'body-md': ['14px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '400' }],
        'body-sm': ['13px', { lineHeight: '18px', letterSpacing: '0px', fontWeight: '400' }],
        'label-lg': ['14px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '600' }],
        'label-md': ['12px', { lineHeight: '16px', letterSpacing: '0.25px', fontWeight: '600' }],
        'mono-md': ['13px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '400' }],
        'mono-sm': ['12px', { lineHeight: '16px', letterSpacing: '0px', fontWeight: '500' }],
      },
      transitionDuration: {
        'state-change': '120ms',
      },
      transitionTimingFunction: {
        'state-change': 'ease-out',
      },
    },
  },
};
  </script>
  <link href="https://fonts.googleapis.com/css2?family=Geist+Mono:wght@400;500&amp;family=Geist:wght@400;500;600&amp;family=Manrope:wght@600;700&amp;display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=block" rel="stylesheet">
  <style>.material-symbols-outlined { display: inline-block; width: 1em; height: 1em; line-height: 1 !important; box-sizing: content-box; overflow: hidden; white-space: nowrap; direction: ltr; vertical-align: middle; }</style>
</head>
<body class="bg-light-surface text-light-on-surface font-body antialiased">
  <div class="min-h-screen flex flex-col">
    <!-- Header -->
    <header class="bg-light-surface-container-lowest border-b border-light-outline-variant">
      <div class="max-w-7xl mx-auto px-page-margin py-gutter-lg flex flex-wrap items-center justify-between gap-gutter-lg">
        <div class="flex items-center gap-gutter-md">
          <div class="w-10 h-10 rounded-md bg-light-primary flex items-center justify-center text-light-on-primary">
            <span class="material-symbols-outlined text-headline-md" aria-hidden="true">receipt_long</span>
          </div>
          <div class="flex flex-col gap-gutter-xs">
            <h1 class="font-headline text-headline-lg text-light-on-surface text-balance">
              Recepción y Validación de Facturas Electrónicas B2B
            </h1>
            <p class="font-body text-body-sm text-light-on-surface-variant text-pretty">
              Validación XML/XSD, firma electrónica SHA-256, receptor autorizado (<span class="font-mono text-mono-sm"><?= e($rifEmpresaReceptora) ?></span>) y persistencia híbrida en <span class="font-mono text-mono-sm">facturas_recibidas</span>.
            </p>
          </div>
        </div>
        <div class="flex items-center gap-gutter-sm">
          <span role="status" class="inline-flex items-center gap-gutter-xs px-gutter-sm py-gutter-xs rounded-sm <?= $dbActiva ? 'bg-success-container text-on-success-container' : 'bg-light-error-container text-light-on-error-container' ?>">
            <span class="inline-block w-2 h-2 rounded-full <?= $dbActiva ? 'bg-success' : 'bg-light-error' ?>" aria-hidden="true"></span>
            <span class="font-body text-label-md"><?= $dbActiva ? 'MySQL + XSD Activo' : 'Error de Conexión MySQL' ?></span>
          </span>
          <span role="status" class="inline-flex items-center px-gutter-sm py-gutter-xs rounded-sm bg-light-surface-container-high text-light-on-surface">
            <span class="font-mono text-mono-sm">factura.xsd · SHA-256</span>
          </span>
        </div>
      </div>
    </header>

    <!-- Main  -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-page-margin py-gutter-xl flex flex-col gap-section">
      <!-- Zona 1: -->
      <section aria-label="Carga y validación de comprobantes" class="grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-stretch">
        <!-- 1. Cargar factura XML de proveedor -->
        <form id="upload-xml-form" method="POST" enctype="multipart/form-data" class="lg:col-span-5 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col justify-between gap-gutter-lg">
          <div class="flex flex-col gap-gutter-md">
            <header class="flex items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h2 class="font-headline text-title-md text-light-on-surface">
                  1. Recibir factura XML de proveedor
                </h2>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  Archivos <span class="font-mono text-mono-sm">.xml</span> hasta 2 MB con firma electrónica y receptor <span class="font-mono text-mono-sm"><?= e($rifEmpresaReceptora) ?></span>.
                </p>
              </div>
              <span class="material-symbols-outlined text-light-primary text-headline-md" aria-hidden="true">upload_file</span>
            </header>

            <label for="archivo_xml" class="border border-dashed border-light-outline-variant rounded-md bg-light-surface-container-low p-gutter-lg flex flex-col items-center justify-center gap-gutter-sm text-center cursor-pointer hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
              <span class="material-symbols-outlined text-headline-lg text-light-primary" aria-hidden="true">cloud_upload</span>
              <span id="file-label" class="font-body text-body-md text-light-on-surface">
                Seleccionar archivo XML del equipo
              </span>
              <span class="font-body text-body-sm text-light-on-surface-variant">
                Se validará contra <span class="font-mono text-mono-sm">factura.xsd</span> y se registrará en MySQL
              </span>
              <input id="archivo_xml" name="archivo_xml" type="file" accept=".xml,text/xml" class="sr-only">
            </label>
          </div>

          <div class="flex items-center justify-between gap-gutter-md pt-gutter-sm border-t border-light-outline-variant">
            <span class="font-mono text-mono-sm text-light-on-surface-variant">POST multipart/form-data</span>
            <button id="btn-procesar-xml" type="submit" class="inline-flex items-center justify-center gap-gutter-sm px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-light-primary transition-colors duration-state-change ease-state-change">
              <span class="material-symbols-outlined text-title-md" aria-hidden="true">check_circle</span>
              <span>Validar y Registrar</span>
            </button>
          </div>
        </form>

        <!-- 2. Pruebas rapidas -->
        <article class="lg:col-span-7 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col justify-between gap-gutter-lg">
          <div class="flex flex-col gap-gutter-md">
            <header class="flex items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h2 class="font-headline text-title-md text-light-on-surface">
                  2. Pruebas rápidas (casos válidos, inválidos, límite y seguridad)
                </h2>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  Ejecute documentos de prueba de <span class="font-mono text-mono-sm">/data/</span> para verificar las validaciones XSD, firma SHA-256, receptor y reglas aritméticas.
                </p>
              </div>
              <span class="material-symbols-outlined text-light-secondary text-headline-md" aria-hidden="true">science</span>
            </header>

            <form method="POST" class="flex flex-col gap-gutter-md">
              <div class="flex flex-col gap-gutter-sm">
                <span class="font-body text-label-md text-light-on-surface-variant">Escenarios de Prueba XML B2B</span>
                <div class="flex flex-wrap items-center gap-gutter-sm">
                  <button type="submit" name="prueba_preset" value="valida" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-success-container text-on-success-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">task_alt</span>
                    <span>XML Válido (factura_valida)</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="firmada" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-success-container text-on-success-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">verified_user</span>
                    <span>XML Válido Firmado</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="limite" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-warning-container text-on-warning-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">tune</span>
                    <span>Caso Límite</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="invalida" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-light-error-container text-light-on-error-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">error</span>
                    <span>XML Inválido (XSD)</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="inconsistente" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-light-error-container text-light-on-error-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">calculate</span>
                    <span>XML Inconsistente (Totales)</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="xxe" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-light-error-container text-light-on-error-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">shield</span>
                    <span>Prueba Seguridad XXE</span>
                  </button>
                </div>
              </div>

              <div class="pt-gutter-md border-t border-light-outline-variant flex flex-wrap items-center justify-between gap-gutter-sm text-body-sm text-light-on-surface-variant">
                <span>Controles activos: <strong class="text-light-on-surface">Anti-XXE</strong> · <strong class="text-light-on-surface">XSD</strong> · <strong class="text-light-on-surface">RIF Receptor</strong> · <strong class="text-light-on-surface">Hash SHA-256</strong> · <strong class="text-light-on-surface">Inmutabilidad PK</strong></span>
              </div>
            </form>
          </div>
        </article>
      </section>

      <!-- Resultado de Validacion y Transformacion XML -> JSON -->
      <?php if ($resultado !== null): ?>
        <?php
          $esExito = !empty($resultado['ok']);
          $jsonExportado = (string)($resultado['json_formateado'] ?? '');
        ?>
        <section id="validation-result-card" aria-live="polite" class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <div class="flex flex-wrap items-center justify-between gap-gutter-md">
            <div class="flex flex-col gap-gutter-xs">
              <h2 class="font-headline text-title-md text-light-on-surface">
                Resultado de validacion y procesamiento B2B
              </h2>
              <?php if ($archivoAnalizado !== ''): ?>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  Archivo evaluado: <span class="font-mono text-mono-sm text-light-on-surface"><?= e(basename($archivoAnalizado)) ?></span>
                </p>
              <?php endif; ?>
            </div>
            <?php if ($jsonExportado !== ''): ?>
              <button id="btn-toggle-json" type="button" class="inline-flex items-center justify-center gap-gutter-xs px-gutter-lg py-gutter-sm rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-lg hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
                <span class="material-symbols-outlined text-title-md" aria-hidden="true">unfold_less</span>
                <span>Ocultar JSON</span>
              </button>
            <?php endif; ?>
          </div>

          <div class="rounded p-gutter-md flex items-center gap-gutter-sm <?= $esExito ? 'bg-success-container text-on-success-container' : 'bg-light-error-container text-light-on-error-container' ?>">
            <span class="material-symbols-outlined text-title-md" aria-hidden="true"><?= $esExito ? 'check_circle' : 'error' ?></span>
            <span class="font-body text-body-md">
              <?php if ($esExito && !empty($resultado['datos'])): ?>
                Factura <strong><?= e($resultado['datos']['metadatos']['numeroDeFactura']) ?></strong> (Proveedor: <?= e($resultado['datos']['proveedor']['rif']) ?>) validada y registrada correctamente en <span class="font-mono text-mono-sm">facturas_recibidas</span>.
              <?php else: ?>
                Documento RECHAZADO: no supero los controles de validacion o persistencia.
              <?php endif; ?>
            </span>
          </div>

          <?php if (!empty($resultado['errores'])): ?>
            <ul class="list-disc list-inside font-mono text-mono-sm text-light-on-error-container bg-light-error-container rounded p-gutter-md flex flex-col gap-gutter-xs">
              <?php foreach ($resultado['errores'] as $err): ?>
                <li><?= e($err) ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if ($jsonExportado !== ''): ?>
            <div id="res-json-container" class="flex flex-col gap-gutter-sm">
              <span class="font-body text-label-md text-light-on-surface-variant">
                Documento JSON estandarizado persistido en <span class="font-mono text-mono-sm">documento_json</span>
              </span>
              <pre class="bg-light-inverse-surface text-light-inverse-on-surface font-mono text-mono-sm p-gutter-lg rounded overflow-x-auto"><?= e($jsonExportado) ?></pre>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <!-- Zona 2: Consulta 1 - Listado General de Facturas Recibidas -->
      <section class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
        <header class="flex flex-wrap items-center justify-between gap-gutter-md">
          <div class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-headline-md text-light-on-surface">
              3. Consulta 1: Facturas Recibidas en MySQL (Relacional + JSON)
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Listado ordenado por fecha de registro combinando columnas relacionales con <span class="font-mono text-mono-sm">documento_json-&gt;&gt;'$.proveedor.nombre'</span> y <span class="font-mono text-mono-sm">JSON_LENGTH</span>.
            </p>
          </div>
          <div class="flex items-center gap-gutter-md">
            <form method="GET" action="index.php" class="flex items-center gap-gutter-xs">
              <?php if ($filtroRif !== ''): ?><input type="hidden" name="rif" value="<?= e($filtroRif) ?>"><?php endif; ?>
              <?php if ($filtroCodigo !== ''): ?><input type="hidden" name="codigo" value="<?= e($filtroCodigo) ?>"><?php endif; ?>
              <label for="limite" class="font-body text-label-md text-light-on-surface-variant">Mostrar:</label>
              <select id="limite" name="limite" onchange="this.form.submit()" class="rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-sm py-gutter-xs font-mono text-mono-sm text-light-on-surface">
                <option value="10" <?= $limite === 10 ? 'selected' : '' ?>>10</option>
                <option value="20" <?= $limite === 20 ? 'selected' : '' ?>>20</option>
                <option value="50" <?= $limite === 50 ? 'selected' : '' ?>>50</option>
                <option value="100" <?= $limite === 100 ? 'selected' : '' ?>>100</option>
              </select>
            </form>
            <?php $totalFacturas = count($facturasRegistradas); ?>
            <span class="font-mono text-mono-sm text-light-on-surface-variant">
              <?= $totalFacturas ?> <?= $totalFacturas === 1 ? 'registro' : 'registros' ?>
            </span>
          </div>
        </header>

        <!-- Tabla Principal de Facturas Recibidas -->
        <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
          <table class="w-full border-collapse text-left">
            <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
              <tr>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">N° Factura </th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Proveedor </th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Emisión</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Moneda</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Ítems</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Subtotal</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">IVA</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Total</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Hash SHA-256</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Revisión / Exportar</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-light-outline-variant">
              <?php if (empty($facturasRegistradas)): ?>
                <tr>
                  <td colspan="10" class="px-gutter-md py-gutter-xl text-center font-body text-body-md text-light-on-surface-variant">
                    Aún no hay facturas registradas en <span class="font-mono text-mono-sm">facturas_recibidas</span>.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($facturasRegistradas as $f): ?>
                  <?php
                    $esSeleccionada = (
                        $detalleSeleccionado !== null
                        && $detalleSeleccionado['numero_factura'] === $f['numero_factura']
                        && $detalleSeleccionado['rif_proveedor'] === $f['rif_proveedor']
                    );
                  ?>
                  <tr class="<?= $esSeleccionada ? 'bg-light-surface-container-low' : '' ?> hover:bg-light-surface-container-low transition-colors duration-state-change ease-state-change">
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface font-medium"><?= e($f['numero_factura']) ?></td>
                    <td class="px-gutter-md py-gutter-md font-body text-body-md text-light-on-surface">
                      <?= e($f['proveedor_nombre'] ?? '—') ?>
                      <span class="block font-mono text-mono-sm text-light-on-surface-variant"><?= e($f['rif_proveedor']) ?></span>
                    </td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant tabular-nums"><?= e($f['fecha_emision']) ?></td>
                    <td class="px-gutter-md py-gutter-md">
                      <span class="inline-flex px-gutter-sm py-gutter-xs rounded-sm bg-light-surface-container-high font-mono text-mono-sm text-light-on-surface"><?= e($f['moneda']) ?></span>
                    </td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-right tabular-nums"><?= (int)($f['cantidad_operaciones'] ?? 0) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant text-right tabular-nums"><?= number_format((float)$f['subtotal'], 2) ?>
                        <?php if ((float)($f['descuento'] ?? 0) > 0): ?>
                          <span class="block mt-0.5 inline-flex items-center px-1.5 py-0.5 rounded-sm bg-success-container text-on-success-container font-mono text-mono-sm">
                            Desc: -<?= number_format((float)$f['descuento'], 2) ?>
                          </span>
                        <?php endif; ?>                
                    </td>

                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant text-right tabular-nums"><?= number_format((float)$f['iva'], 2) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface font-medium text-right tabular-nums"><?= number_format((float)$f['total_general'], 2) ?></td>
                    <td class="px-gutter-md py-gutter-md">
                      <span title="<?= e($f['hash_documento']) ?>" class="inline-flex items-center gap-gutter-xs px-gutter-sm py-gutter-xs rounded-sm bg-success-container text-on-success-container font-mono text-mono-sm">
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">verified</span>
                        <span><?= e(substr((string)$f['hash_documento'], 0, 10)) ?>…</span>
                      </span>
                    </td>
                    <td class="px-gutter-md py-gutter-md text-right">
                      <div class="inline-flex items-center gap-gutter-xs">
                        <a href="<?= e(buildQueryUrl(['ver_num' => $f['numero_factura'], 'ver_rif' => $f['rif_proveedor']])) ?>#detalle-panel" class="px-gutter-sm py-gutter-xs rounded bg-light-primary text-light-on-primary font-body text-label-md hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">Inspeccionar</a>
                        <a href="?descargar_json=<?= urlencode((string)$f['numero_factura']) ?>&amp;rif_prov=<?= urlencode((string)$f['rif_proveedor']) ?>" class="px-gutter-sm py-gutter-xs rounded bg-light-secondary text-light-on-secondary font-body text-label-md hover:bg-light-tertiary-container transition-colors duration-state-change ease-state-change">Exportar JSON</a>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <!-- Inspector Documental (documento_json decodificado) -->
        <?php if ($detalleSeleccionado !== null): ?>
          <?php $doc = $detalleSeleccionado['documento']; ?>
          <div id="detalle-panel" class="border border-light-outline-variant rounded-md bg-light-surface-container-low p-gutter-xl flex flex-col gap-gutter-lg">
            <div class="flex flex-wrap items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h3 class="font-headline text-title-md text-light-on-surface">
                  Inspeccion Documental: Factura <?= e($detalleSeleccionado['numero_factura']) ?> · <?= e($detalleSeleccionado['rif_proveedor']) ?>
                </h3>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  <strong>Receptor:</strong> <?= e($doc['receptor']['nombre'] ?? '') ?> (<?= e($doc['receptor']['rif'] ?? '') ?>) —
                  <strong>Firmado por:</strong> <?= e($doc['firmaElectronica']['firmadoPor'] ?? '') ?> (<?= e($doc['firmaElectronica']['algoritmo'] ?? '') ?>)
                </p>
              </div>
              <a href="<?= e(buildQueryUrl(['ver_num' => null, 'ver_rif' => null])) ?>" aria-label="Cerrar inspección documental" class="inline-flex items-center justify-center w-9 h-9 rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface-variant hover:text-light-on-surface transition-colors duration-state-change ease-state-change">
                <span class="material-symbols-outlined text-title-md">close</span>
              </a>
            </div>

            <!-- Tabla de operaciones extraidas de documento_json -->
            <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
              <table class="w-full border-collapse text-left">
                <thead class="bg-light-surface-container border-b border-light-outline-variant">
                  <tr>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Código</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Producto</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Descripción (Opcional)</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Cant.</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">P. Unitario</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total Línea</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-light-outline-variant">
                  <?php foreach ($doc['operaciones'] ?? [] as $op): ?>
                    <tr>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface"><?= e($op['codigo']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface"><?= e($op['nombreProducto']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface-variant"><?= e($op['descripcion'] ?? '—') ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= (int)$op['cantidad'] ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$op['precioUnidad'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm font-medium text-right tabular-nums"><?= number_format((float)$op['totalLinea'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface-variant">
                Contenido integro de la columna <span class="font-mono text-mono-sm text-light-on-surface">documento_json</span>
              </span>
              <pre class="bg-light-inverse-surface text-light-inverse-on-surface font-mono text-mono-sm p-gutter-lg rounded overflow-x-auto"><?= e($detalleSeleccionado['json_raw']) ?></pre>
            </div>
          </div>
        <?php endif; ?>
      </section>

      <!-- Zona 3: Consulta 2 (JSON_CONTAINS por codigo) + Consulta 3 (Revision por Proveedor) -->
      <section class="grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-stretch">
        <!-- Consulta 2: Busqueda semiestructurada por codigo de producto dentro de operaciones[] -->
        <article class="lg:col-span-6 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <header class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-title-md text-light-on-surface">
              4. Consulta 2: Busqueda en JSON por Codigo de Operacion (<span class="font-mono text-mono-sm">JSON_CONTAINS</span>)
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Filtra facturas inspeccionando el arreglo semiestructurado <span class="font-mono text-mono-sm">documento_json-&gt;'$.operaciones'</span>.
            </p>
          </header>

          <form method="GET" action="index.php" class="flex flex-wrap items-end gap-gutter-sm">
            <?php if ($filtroRif !== ''): ?><input type="hidden" name="rif" value="<?= e($filtroRif) ?>"><?php endif; ?>
            <?php if ($limite !== 20): ?><input type="hidden" name="limite" value="<?= $limite ?>"><?php endif; ?>

            <label class="flex-1 min-w-[200px] flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface">Código de Producto / Servicio</span>
              <input name="codigo" type="text" value="<?= e($filtroCodigo) ?>" placeholder="Ej: PROD-001" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-mono text-mono-md text-light-on-surface placeholder:text-light-on-surface-variant focus:border-light-primary focus:ring-1 focus:ring-light-primary">
            </label>

            <button type="submit" class="inline-flex items-center justify-center gap-gutter-xs px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">
              <span class="material-symbols-outlined text-title-md" aria-hidden="true">search</span>
              <span>Buscar</span>
            </button>

            <?php if ($filtroCodigo !== ''): ?>
              <a href="<?= e(buildQueryUrl(['codigo' => null])) ?>" class="inline-flex items-center justify-center px-gutter-md py-gutter-sm rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-lg hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
                <span>Limpiar</span>
              </a>
            <?php endif; ?>
          </form>

          <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
            <table class="w-full border-collapse text-left">
              <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
                <tr>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">N° Factura</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Proveedor</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Emisión</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-light-outline-variant">
                <?php if ($filtroCodigo === ''): ?>
                  <tr>
                    <td colspan="4" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      Ingrese un codigo de producto para consultar dentro de <span class="font-mono text-mono-sm">operaciones[]</span>.
                    </td>
                  </tr>
                <?php elseif (empty($resultadosPorCodigo)): ?>
                  <tr>
                    <td colspan="4" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      No se encontraron facturas con el codigo <span class="font-mono text-mono-sm"><?= e($filtroCodigo) ?></span>.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($resultadosPorCodigo as $rc): ?>
                    <tr class="hover:bg-light-surface-container-low">
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface font-medium"><?= e($rc['numero_factura']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface">
                        <?= e($rc['proveedor_nombre'] ?? '—') ?>
                        <span class="block font-mono text-mono-sm text-light-on-surface-variant"><?= e($rc['rif_proveedor']) ?></span>
                      </td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface-variant tabular-nums"><?= e($rc['fecha_emision']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm font-medium text-right tabular-nums"><?= e($rc['moneda']) ?> <?= number_format((float)$rc['total_general'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </article>

        <!-- Consulta 3: Revisión de facturas por RIF de Proveedor -->
        <article class="lg:col-span-6 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <header class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-title-md text-light-on-surface">
              5. Consulta 3: Revisión por RIF de Proveedor
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Audita todos los comprobantes recibidos de un emisor específico (<span class="font-mono text-mono-sm">WHERE rif_proveedor = :rif</span>).
            </p>
          </header>

          <form method="GET" action="index.php" class="flex flex-wrap items-end gap-gutter-sm">
            <?php if ($filtroCodigo !== ''): ?><input type="hidden" name="codigo" value="<?= e($filtroCodigo) ?>"><?php endif; ?>
            <?php if ($limite !== 20): ?><input type="hidden" name="limite" value="<?= $limite ?>"><?php endif; ?>

            <label class="flex-1 min-w-[200px] flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface">RIF del Proveedor</span>
              <input name="rif" type="text" value="<?= e($filtroRif) ?>" placeholder="Ej: J-30123456-7" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-mono text-mono-md text-light-on-surface placeholder:text-light-on-surface-variant focus:border-light-primary focus:ring-1 focus:ring-light-primary">
            </label>

            <button type="submit" class="inline-flex items-center justify-center gap-gutter-xs px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">
              <span class="material-symbols-outlined text-title-md" aria-hidden="true">domain_verification</span>
              <span>Consultar Emisor</span>
            </button>

            <?php if ($filtroRif !== ''): ?>
              <a href="<?= e(buildQueryUrl(['rif' => null])) ?>" class="inline-flex items-center justify-center px-gutter-md py-gutter-sm rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-lg hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
                <span>Limpiar</span>
              </a>
            <?php endif; ?>
          </form>

          <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
            <table class="w-full border-collapse text-left">
              <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
                <tr>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">N° Factura</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Emisión</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Subtotal</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">IVA</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-light-outline-variant">
                <?php if ($filtroRif === ''): ?>
                  <tr>
                    <td colspan="5" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      Ingrese un RIF de proveedor para auditar sus facturas recibidas.
                    </td>
                  </tr>
                <?php elseif (empty($resultadosPorProveedor)): ?>
                  <tr>
                    <td colspan="5" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      No hay facturas registradas para el RIF <span class="font-mono text-mono-sm"><?= e($filtroRif) ?></span>.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($resultadosPorProveedor as $rp): ?>
                    <tr class="hover:bg-light-surface-container-low">
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface font-medium"><?= e($rp['numero_factura']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface-variant tabular-nums"><?= e($rp['fecha_emision']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$rp['subtotal'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$rp['iva'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm font-medium text-right tabular-nums"><?= e($rp['moneda']) ?> <?= number_format((float)$rp['total_general'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </article>
      </section>
    </main>
  </div>

  <script>
    (function () {
      var fileInput = document.getElementById('archivo_xml');
      var fileLabel = document.getElementById('file-label');
      if (fileInput && fileLabel) {
        fileInput.addEventListener('change', function () {
          if (fileInput.files && fileInput.files.length > 0) {
            fileLabel.textContent = fileInput.files[0].name;
          }
        });
      }

      var btnToggleJson = document.getElementById('btn-toggle-json');
      var resJsonContainer = document.getElementById('res-json-container');
      if (btnToggleJson && resJsonContainer) {
        btnToggleJson.addEventListener('click', function () {
          var isHidden = resJsonContainer.classList.toggle('hidden');
          btnToggleJson.querySelector('span:last-child').textContent = isHidden ? 'Mostrar JSON' : 'Ocultar JSON';
          btnToggleJson.querySelector('.material-symbols-outlined').textContent = isHidden ? 'unfold_more' : 'unfold_less';
        });
      }
    })();
  </script>
</body>
</html>