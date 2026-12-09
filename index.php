<?php

require_once __DIR__ . '/src/FacturaProcessor.php';

function e(mixed $valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function buildQueryUrl(array $overrides = []): string
{
    $params = [
        'moneda'    => $_GET['moneda'] ?? '',
        'firma'     => $_GET['firma'] ?? '',
        'codigo'    => $_GET['codigo'] ?? '',
        'algoritmo' => $_GET['algoritmo'] ?? '',
        'desc_prov' => $_GET['desc_prov'] ?? '',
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

$xsdPath    = __DIR__ . '/schemas/factura.xsd';
$outputDir  = __DIR__ . '/output';
$uploadsDir = __DIR__ . '/output/uploads';

$resultado           = null;
$archivoAnalizado    = '';
$facturasRegistradas = [];
$resumenProveedores  = [];
$resultadosJsonMeta  = [];
$detalleSeleccionado = null;
$dbActiva            = true;

$filtroMoneda    = trim((string)($_GET['moneda'] ?? ''));
$filtroFirma     = trim((string)($_GET['firma'] ?? ''));
$filtroCodigo    = trim((string)($_GET['codigo'] ?? ''));
$filtroAlgoritmo = trim((string)($_GET['algoritmo'] ?? ''));
$filtroDescProv  = trim((string)($_GET['desc_prov'] ?? ''));

try {
    $processor = new FacturaProcessor($xsdPath);

    // Descarga en XML o JSON
    if (isset($_GET['descargar_xml'])) {
        $idXml = (int)$_GET['descargar_xml'];
        if ($idXml > 0) {
            $xmlExportado = $processor->exportarFacturaXml($idXml);
            if ($xmlExportado !== null) {
                header('Content-Type: application/xml; charset=utf-8');
                header('Content-Disposition: attachment; filename="factura_' . $idXml . '.xml"');
                echo $xmlExportado;
                exit;
            }
        }
        http_response_code(404);
        exit('Factura no encontrada para exportación XML.');
    }

    if (isset($_GET['descargar_json'])) {
        $numSeguro = basename((string)$_GET['descargar_json']);
        if (preg_match('/^[A-Za-z0-9._-]+$/', $numSeguro) === 1 && !str_contains($numSeguro, '..')) {
            $dirReal = realpath($outputDir);
            if ($dirReal !== false) {
                $rutaJson = $dirReal . DIRECTORY_SEPARATOR . $numSeguro . '.json';
                if (is_file($rutaJson)) {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Content-Disposition: attachment; filename="' . $numSeguro . '.json"');
                    readfile($rutaJson);
                    exit;
                }
            }
        }
        http_response_code(404);
        exit('Archivo JSON no encontrado.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $presets = [
            'valida'        => __DIR__ . '/data/factura_valida.xml',
            'firmada'       => __DIR__ . '/data/factura_valida_firmada.xml',
            'limite'        => __DIR__ . '/data/factura_limite.xml',
            'invalida'      => __DIR__ . '/data/factura_invalida.xml',
            'inconsistente' => __DIR__ . '/data/factura_inconsistente.xml',
            'xxe'           => __DIR__ . '/data/factura_xxe_invalida.xml',
        ];

        if (!empty($_POST['prueba_preset']) && isset($presets[$_POST['prueba_preset']])) {
            $archivoAnalizado = $presets[$_POST['prueba_preset']];
            $resultado = $processor->procesar($archivoAnalizado, $outputDir);
        } elseif (isset($_FILES['archivo_xml'])) {
            $file = $_FILES['archivo_xml'];
            if ((int)$file['error'] === UPLOAD_ERR_NO_FILE) {
                $resultado = ['exito' => false, 'mensaje' => 'Seleccione un archivo XML antes de procesar.'];
            } elseif ((int)$file['error'] !== UPLOAD_ERR_OK) {
                $resultado = ['exito' => false, 'mensaje' => 'Error al subir el archivo XML.'];
            } elseif ((int)$file['size'] <= 0 || (int)$file['size'] > 2097152) {
                $resultado = ['exito' => false, 'mensaje' => 'El archivo debe pesar entre 1 byte y 2 MB.'];
            } else {
                $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
                if ($ext !== 'xml') {
                    $resultado = ['exito' => false, 'mensaje' => 'Solo se permiten archivos con extensión .xml.'];
                } else {
                    if (!is_dir($uploadsDir)) {
                        mkdir($uploadsDir, 0775, true);
                    }
                    $nombreSeguro = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$file['name']));
                    $destino = $uploadsDir . '/' . time() . '_' . bin2hex(random_bytes(4)) . '_' . $nombreSeguro;

                    if (move_uploaded_file($file['tmp_name'], $destino)) {
                        $archivoAnalizado = $nombreSeguro;
                        $resultado = $processor->procesar($destino, $outputDir);
                    } else {
                        $resultado = ['exito' => false, 'mensaje' => 'No se pudo almacenar temporalmente el archivo subido.'];
                    }
                }
            }
        }
    }

    // Consultas en MySQL 
    $firmaBool = null;
    if ($filtroFirma === '1') {
        $firmaBool = true;
    } elseif ($filtroFirma === '0') {
        $firmaBool = false;
    }

    $facturasRegistradas = $processor->listarFacturas(
        $filtroMoneda !== '' ? $filtroMoneda : null,
        $firmaBool,
        $filtroCodigo !== '' ? $filtroCodigo : null
    );

    $resumenProveedores = $processor->resumenPorProveedor();

    $resultadosJsonMeta = $processor->buscarPorMetadataJson(
        $filtroAlgoritmo !== '' ? $filtroAlgoritmo : null,
        $filtroDescProv !== '' ? $filtroDescProv : null
    );

    if (isset($_GET['ver_detalle'])) {
        $idDetalle = (int)$_GET['ver_detalle'];
        if ($idDetalle > 0) {
            $detalleSeleccionado = $processor->obtenerDetalleFactura($idDetalle);
        }
    }
} catch (Throwable $e) {
    $dbActiva = false;
    $resultado = ['exito' => false, 'mensaje' => 'Error interno del sistema al procesar la solicitud.'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Gestión de Facturas Electrónicas (XML / XSD / JSON / MySQL)</title>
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
        'dark-primary': '#FFB2BA',
        'dark-on-primary': '#670020',
        'dark-primary-container': '#9F1239',
        'dark-on-primary-container': '#FFADB6',
        'dark-secondary': '#6BD8CB',
        'dark-on-secondary': '#003732',
        'dark-secondary-container': '#29A195',
        'dark-on-secondary-container': '#001D1A',
        'dark-tertiary': '#8BD5B8',
        'dark-on-tertiary': '#003829',
        'dark-tertiary-container': '#005C45',
        'dark-on-tertiary-container': '#88D2B5',
        'dark-error': '#FFB4AB',
        'dark-on-error': '#690005',
        'dark-error-container': '#93000A',
        'dark-on-error-container': '#FFDAD6',
        'dark-background': '#131314',
        'dark-on-background': '#E4E2E2',
        'dark-surface': '#131314',
        'dark-surface-dim': '#131314',
        'dark-surface-bright': '#393939',
        'dark-surface-container-lowest': '#0E0E0F',
        'dark-surface-container-low': '#1B1B1C',
        'dark-surface-container': '#1F2020',
        'dark-surface-container-high': '#2A2A2A',
        'dark-surface-container-highest': '#353535',
        'dark-on-surface': '#E4E2E2',
        'dark-surface-variant': '#594143',
        'dark-on-surface-variant': '#E0BEC1',
        'dark-outline': '#A8898C',
        'dark-outline-variant': '#594143',
        'dark-inverse-surface': '#E4E2E2',
        'dark-inverse-on-surface': '#303031',
        'dark-inverse-primary': '#B32446',
        'dark-shadow': '#000000',
        'dark-scrim': '#000000',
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
        'display-lg': ['36px', { lineHeight: '44px', letterSpacing: '-0.5px', fontWeight: '700' }],
        'display-lg-mobile': ['28px', { lineHeight: '36px', letterSpacing: '-0.25px', fontWeight: '700' }],
        'headline-lg': ['24px', { lineHeight: '32px', letterSpacing: '-0.25px', fontWeight: '700' }],
        'headline-md': ['20px', { lineHeight: '28px', letterSpacing: '-0.15px', fontWeight: '600' }],
        'title-md': ['16px', { lineHeight: '24px', letterSpacing: '0px', fontWeight: '600' }],
        'body-md': ['14px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '400' }],
        'body-sm': ['13px', { lineHeight: '18px', letterSpacing: '0px', fontWeight: '400' }],
        'label-lg': ['14px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '600' }],
        'label-md': ['12px', { lineHeight: '16px', letterSpacing: '0.25px', fontWeight: '600' }],
        'label-sm': ['11px', { lineHeight: '14px', letterSpacing: '0.4px', fontWeight: '600' }],
        'mono-md': ['13px', { lineHeight: '20px', letterSpacing: '0px', fontWeight: '400' }],
        'mono-sm': ['12px', { lineHeight: '16px', letterSpacing: '0px', fontWeight: '500' }],
      },
      transitionDuration: {
        'state-change': '120ms',
        'surface-enter': '200ms',
        'surface-exit': '140ms',
      },
      transitionDelay: {
        'state-change': '0ms',
        'surface-enter': '0ms',
        'surface-exit': '0ms',
      },
      transitionTimingFunction: {
        'state-change': 'ease-out',
        'surface-enter': 'cubic-bezier(0.2, 0, 0, 1)',
        'surface-exit': 'cubic-bezier(0.3, 0, 1, 1)',
      },
    },
  },
};
  </script>
  <link href="https://fonts.googleapis.com/css2?family=Geist+Mono:wght@400;500&amp;family=Geist:wght@400;500;600&amp;family=Manrope:wght@600;700&amp;display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=block" rel="stylesheet">
  <style>.material-symbols-outlined, .material-symbols-rounded, .material-symbols-sharp, .material-icons { display: inline-block; width: 1em; height: 1em; line-height: 1 !important; box-sizing: content-box; overflow: hidden; white-space: nowrap; direction: ltr; vertical-align: middle; }</style>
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
              Gestión e Intercambio de Facturas Electrónicas
            </h1>
            <p class="font-body text-body-sm text-light-on-surface-variant text-pretty">
              Validación XML/XSD con PHP, persistencia híbrida Relacional + JSON en MySQL y exportación estandarizada XML ↔ JSON.
            </p>
          </div>
        </div>
        <div class="flex items-center gap-gutter-sm">
          <span role="status" class="inline-flex items-center gap-gutter-xs px-gutter-sm py-gutter-xs rounded-sm <?= $dbActiva ? 'bg-success-container text-on-success-container' : 'bg-light-error-container text-light-on-error-container' ?>">
            <span class="inline-block w-2 h-2 rounded-full <?= $dbActiva ? 'bg-success' : 'bg-light-error' ?>" aria-hidden="true"></span>
            <span class="font-body text-label-md"><?= $dbActiva ? 'MySQL + XSD Activo' : 'Error de Conexión MySQL' ?></span>
          </span>
          <span role="status" class="inline-flex items-center px-gutter-sm py-gutter-xs rounded-sm bg-light-surface-container-high text-light-on-surface">
            <span class="font-mono text-mono-sm">factura.xsd</span>
          </span>
        </div>
      </div>
    </header>

    <!-- Main Workbench -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-page-margin py-gutter-xl flex flex-col gap-section">
      <!-- Zone 1: Upload + Quick Presets -->
      <section aria-label="Carga y validación de comprobantes" class="grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-stretch">
        <!-- 1. Cargar factura XML de proveedor -->
        <form id="upload-xml-form" method="POST" enctype="multipart/form-data" class="lg:col-span-5 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col justify-between gap-gutter-lg">
          <div class="flex flex-col gap-gutter-md">
            <header class="flex items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h2 class="font-headline text-title-md text-light-on-surface">
                  1. Cargar factura XML de proveedor
                </h2>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  Solo archivos <span class="font-mono text-mono-sm">.xml</span> hasta 2 MB. Validación contra <span class="font-mono text-mono-sm">factura.xsd</span>.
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
                Se almacenará en <span class="font-mono text-mono-sm">/output/uploads</span> y se transformará a JSON
              </span>
              <input id="archivo_xml" name="archivo_xml" type="file" accept=".xml,text/xml" class="sr-only">
            </label>
          </div>

          <div class="flex items-center justify-between gap-gutter-md pt-gutter-sm border-t border-light-outline-variant">
            <span class="font-mono text-mono-sm text-light-on-surface-variant">POST multipart/form-data</span>
            <button id="btn-procesar-xml" type="submit" class="inline-flex items-center justify-center gap-gutter-sm px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-light-primary transition-colors duration-state-change ease-state-change">
              <span class="material-symbols-outlined text-title-md" aria-hidden="true">check_circle</span>
              <span>Validar y Procesar</span>
            </button>
          </div>
        </form>

        <!-- 2. Pruebas rápidas -->
        <article class="lg:col-span-7 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col justify-between gap-gutter-lg">
          <div class="flex flex-col gap-gutter-md">
            <header class="flex items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h2 class="font-headline text-title-md text-light-on-surface">
                  2. Pruebas rápidas (casos válidos, inválidos, límite y seguridad)
                </h2>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  Ejecute presets XML de <span class="font-mono text-mono-sm">/data/</span> para inspeccionar la respuesta del procesador y la exportación a JSON.
                </p>
              </div>
              <span class="material-symbols-outlined text-light-secondary text-headline-md" aria-hidden="true">science</span>
            </header>

            <form method="POST" class="flex flex-col gap-gutter-md">
              <div class="flex flex-col gap-gutter-sm">
                <span class="font-body text-label-md text-light-on-surface-variant">Presets XML / XSD</span>
                <div class="flex flex-wrap items-center gap-gutter-sm">
                  <button type="submit" name="prueba_preset" value="valida" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-success-container text-on-success-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">task_alt</span>
                    <span>XML Válido (factura_valida)</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="firmada" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-success-container text-on-success-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">verified_user</span>
                    <span>XML Válido c/ Firma</span>
                  </button>
                  <button type="submit" name="prueba_preset" value="limite" class="inline-flex items-center gap-gutter-xs px-gutter-md py-gutter-sm rounded bg-warning-container text-on-warning-container font-body text-label-md hover:opacity-90 transition-opacity duration-state-change ease-state-change">
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">tune</span>
                    <span>Caso Límite (mínimo)</span>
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
            </form>
          </div>
        </article>
      </section>

      <!-- Resultado de Validación y Transformación XML -->
      <?php if ($resultado !== null): ?>
        <?php
          $esExito = !empty($resultado['exito']);
          $jsonExportado = !empty($resultado['datos_json'])
              ? json_encode($resultado['datos_json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
              : '';
        ?>
        <section id="validation-result-card" aria-live="polite" class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <div class="flex flex-wrap items-center justify-between gap-gutter-md">
            <div class="flex flex-col gap-gutter-xs">
              <h2 class="font-headline text-title-md text-light-on-surface">
                Resultado de validación y procesamiento XML
              </h2>
              <p class="font-body text-body-sm text-light-on-surface-variant">
                <?php if ($archivoAnalizado !== ''): ?>
                  Archivo evaluado: <span class="font-mono text-mono-sm text-light-on-surface"><?= e(basename($archivoAnalizado)) ?></span>
                <?php endif; ?>
                <?php if (!empty($resultado['archivo_json'])): ?>
                  <span> · Exportado: <span class="font-mono text-mono-sm text-light-secondary"><?= e(basename((string)$resultado['archivo_json'])) ?></span></span>
                <?php endif; ?>
              </p>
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
            <span class="font-body text-body-md"><?= e($resultado['mensaje']) ?></span>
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
                Transformación a JSON estandarizado
              </span>
              <pre class="bg-light-inverse-surface text-light-inverse-on-surface font-mono text-mono-sm p-gutter-lg rounded overflow-x-auto"><?= e($jsonExportado) ?></pre>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <!-- Zone 2: 3. Consultas en MySQL (Relacional + Datos Semiestructurados JSON) -->
      <section class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
        <header class="flex flex-wrap items-center justify-between gap-gutter-md">
          <div class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-headline-md text-light-on-surface">
              3. Consultas en MySQL (Relacional + Datos Semiestructurados JSON)
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Filtre por columnas relacionales o consulte nodos JSON mediante <span class="font-mono text-mono-sm">JSON_EXTRACT</span> y <span class="font-mono text-mono-sm">JSON_CONTAINS</span>.
            </p>
          </div>
          <?php $totalFacturas = count($facturasRegistradas); ?>
          <span class="font-mono text-mono-sm text-light-on-surface-variant">
            <?= $totalFacturas ?> <?= $totalFacturas === 1 ? 'factura encontrada' : 'facturas encontradas' ?>
          </span>
        </header>

        <!-- Filtros -->
        <form method="GET" action="index.php" class="grid grid-cols-1 md:grid-cols-12 gap-gutter-md items-end bg-light-surface-container-low p-gutter-lg rounded border border-light-outline-variant">
          <?php if ($filtroAlgoritmo !== ''): ?>
            <input type="hidden" name="algoritmo" value="<?= e($filtroAlgoritmo) ?>">
          <?php endif; ?>
          <?php if ($filtroDescProv !== ''): ?>
            <input type="hidden" name="desc_prov" value="<?= e($filtroDescProv) ?>">
          <?php endif; ?>

          <label class="md:col-span-3 flex flex-col gap-gutter-xs">
            <span class="font-body text-label-md text-light-on-surface">Moneda (Relacional)</span>
            <select name="moneda" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-body text-body-md text-light-on-surface focus:border-light-primary focus:ring-1 focus:ring-light-primary">
              <option value="">Todas</option>
              <option value="USD" <?= $filtroMoneda === 'USD' ? 'selected' : '' ?>>USD</option>
              <option value="VES" <?= $filtroMoneda === 'VES' ? 'selected' : '' ?>>VES</option>
              <option value="EUR" <?= $filtroMoneda === 'EUR' ? 'selected' : '' ?>>EUR</option>
            </select>
          </label>

          <label class="md:col-span-3 flex flex-col gap-gutter-xs">
            <span class="font-body text-label-md text-light-on-surface">Firma Electrónica ($.tiene_firma)</span>
            <select name="firma" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-body text-body-md text-light-on-surface focus:border-light-primary focus:ring-1 focus:ring-light-primary">
              <option value="">Todas</option>
              <option value="1" <?= $filtroFirma === '1' ? 'selected' : '' ?>>Solo firmadas</option>
              <option value="0" <?= $filtroFirma === '0' ? 'selected' : '' ?>>Sin firma</option>
            </select>
          </label>

          <label class="md:col-span-3 flex flex-col gap-gutter-xs">
            <span class="font-body text-label-md text-light-on-surface">Código Producto (JSON_CONTAINS)</span>
            <input name="codigo" type="text" value="<?= e($filtroCodigo) ?>" placeholder="Ej: ELEC-101" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-mono text-mono-md text-light-on-surface placeholder:text-light-on-surface-variant focus:border-light-primary focus:ring-1 focus:ring-light-primary">
          </label>

          <div class="md:col-span-3 flex items-center gap-gutter-sm">
            <button type="submit" class="flex-1 inline-flex items-center justify-center gap-gutter-xs px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">
              <span>Filtrar</span>
            </button>
            <a href="index.php" class="inline-flex items-center justify-center px-gutter-md py-gutter-sm rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-lg hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
              <span>Limpiar</span>
            </a>
          </div>
        </form>

        <!-- Tabla de Facturas -->
        <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
          <table class="w-full border-collapse text-left">
            <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
              <tr>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">ID</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">N° Factura</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Fecha</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Moneda</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Proveedor</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Desc.</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">IVA</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Total</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant">Firma (JSON)</th>
                <th scope="col" class="px-gutter-md py-gutter-md font-body text-label-md text-light-on-surface-variant text-right">Acciones / Intercambio</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-light-outline-variant">
              <?php if (empty($facturasRegistradas)): ?>
                <tr>
                  <td colspan="10" class="px-gutter-md py-gutter-xl text-center font-body text-body-md text-light-on-surface-variant">
                    No hay facturas que coincidan con los filtros seleccionados.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($facturasRegistradas as $f): ?>
                  <?php
                    $tieneFirma = ($f['tiene_firma'] === 'true' || $f['tiene_firma'] === '1');
                    $esSeleccionada = ($detalleSeleccionado !== null && (int)$detalleSeleccionado['factura']['id'] === (int)$f['id']);
                  ?>
                  <tr class="<?= $esSeleccionada ? 'bg-light-surface-container-low' : '' ?> hover:bg-light-surface-container-low transition-colors duration-state-change ease-state-change">
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant tabular-nums"><?= e($f['id']) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface font-medium"><?= e($f['numero_factura']) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant tabular-nums"><?= e($f['fecha_emision']) ?></td>
                    <td class="px-gutter-md py-gutter-md">
                      <span class="inline-flex px-gutter-sm py-gutter-xs rounded-sm bg-light-surface-container-high font-mono text-mono-sm text-light-on-surface"><?= e($f['moneda']) ?></span>
                    </td>
                    <td class="px-gutter-md py-gutter-md font-body text-body-md text-light-on-surface">
                      <?= e($f['proveedor_nombre']) ?> <span class="font-mono text-mono-sm text-light-on-surface-variant">(<?= e($f['proveedor_rif']) ?>)</span>
                    </td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant text-right tabular-nums"><?= number_format((float)$f['descuento'], 2) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface-variant text-right tabular-nums"><?= number_format((float)$f['impuesto'], 2) ?></td>
                    <td class="px-gutter-md py-gutter-md font-mono text-mono-md text-light-on-surface font-medium text-right tabular-nums"><?= number_format((float)$f['total'], 2) ?></td>
                    <td class="px-gutter-md py-gutter-md">
                      <?php if ($tieneFirma): ?>
                        <span class="inline-flex items-center gap-gutter-xs px-gutter-sm py-gutter-xs rounded-sm bg-success-container text-on-success-container font-body text-label-md">
                          <span class="material-symbols-outlined text-body-sm" aria-hidden="true">verified</span>
                          <span><?= e($f['algoritmo_firma'] ?: 'Firmada') ?></span>
                        </span>
                      <?php else: ?>
                        <span class="inline-flex items-center px-gutter-sm py-gutter-xs rounded-sm bg-light-surface-container-high text-light-on-surface-variant font-body text-label-md">No</span>
                      <?php endif; ?>
                    </td>
                    <td class="px-gutter-md py-gutter-md text-right">
                      <div class="inline-flex items-center gap-gutter-xs">
                        <a href="<?= e(buildQueryUrl(['ver_detalle' => (int)$f['id']])) ?>#detalle-panel" class="px-gutter-sm py-gutter-xs rounded bg-light-primary text-light-on-primary font-body text-label-md hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">Detalle</a>
                        <a href="?descargar_json=<?= urlencode((string)$f['numero_factura']) ?>" class="px-gutter-sm py-gutter-xs rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-md hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">JSON</a>
                        <a href="?descargar_xml=<?= (int)$f['id'] ?>" class="px-gutter-sm py-gutter-xs rounded bg-light-secondary text-light-on-secondary font-body text-label-md hover:bg-light-tertiary-container transition-colors duration-state-change ease-state-change">XML</a>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <!-- Inline Detail Inspector (JOIN + JSON decodificado) -->
        <?php if ($detalleSeleccionado !== null): ?>
          <?php $fac = $detalleSeleccionado['factura']; ?>
          <div id="detalle-panel" class="border border-light-outline-variant rounded-md bg-light-surface-container-low p-gutter-xl flex flex-col gap-gutter-lg">
            <div class="flex flex-wrap items-start justify-between gap-gutter-md">
              <div class="flex flex-col gap-gutter-xs">
                <h3 class="font-headline text-title-md text-light-on-surface">
                  Detalle de Factura <?= e($fac['numero_factura']) ?> (JOIN + JSON decodificado)
                </h3>
                <p class="font-body text-body-sm text-light-on-surface-variant">
                  <strong>Receptor:</strong> <?= e($fac['receptor_nombre']) ?> (<?= e($fac['receptor_rif']) ?>) —
                  <strong>IVA (<?= number_format((float)$fac['iva_porcentaje'], 2) ?>%):</strong> <?= e($fac['moneda']) ?> <?= number_format((float)$fac['impuesto'], 2) ?>
                </p>
              </div>
              <a href="<?= e(buildQueryUrl(['ver_detalle' => null])) ?>" aria-label="Cerrar detalle de factura" class="inline-flex items-center justify-center w-9 h-9 rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface-variant hover:text-light-on-surface transition-colors duration-state-change ease-state-change">
                <span class="material-symbols-outlined text-title-md">close</span>
              </a>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-gutter-md">
              <div class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md px-gutter-md py-gutter-sm flex flex-col gap-gutter-xs">
                <span class="font-body text-label-md text-light-on-surface-variant">Subtotal</span>
                <span class="font-mono text-mono-md text-light-on-surface tabular-nums"><?= e($fac['moneda']) ?> <?= number_format((float)$fac['subtotal'], 2) ?></span>
              </div>
              <div class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md px-gutter-md py-gutter-sm flex flex-col gap-gutter-xs">
                <span class="font-body text-label-md text-light-on-surface-variant">Descuento</span>
                <span class="font-mono text-mono-md text-light-on-surface tabular-nums"><?= e($fac['moneda']) ?> <?= number_format((float)$fac['descuento'], 2) ?></span>
              </div>
              <div class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md px-gutter-md py-gutter-sm flex flex-col gap-gutter-xs">
                <span class="font-body text-label-md text-light-on-surface-variant">IVA (<?= number_format((float)$fac['iva_porcentaje'], 2) ?>%)</span>
                <span class="font-mono text-mono-md text-light-on-surface font-medium tabular-nums"><?= e($fac['moneda']) ?> <?= number_format((float)$fac['impuesto'], 2) ?></span>
              </div>
              <div class="bg-light-surface-container-lowest border border-light-outline-variant rounded-md px-gutter-md py-gutter-sm flex flex-col gap-gutter-xs">
                <span class="font-body text-label-md text-light-on-surface-variant">Total</span>
                <span class="font-mono text-mono-md text-light-primary font-semibold tabular-nums"><?= e($fac['moneda']) ?> <?= number_format((float)$fac['total'], 2) ?></span>
              </div>
            </div>

            <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
              <table class="w-full border-collapse text-left">
                <thead class="bg-light-surface-container border-b border-light-outline-variant">
                  <tr>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Código</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Producto</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Descripción combinada</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Cant.</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">P. Unitario</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total Línea</th>
                    <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Atributos JSON</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-light-outline-variant">
                  <?php foreach ($detalleSeleccionado['detalles'] as $det): ?>
                    <tr>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface"><?= e($det['codigo_producto']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface"><?= e($det['nombre_producto']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface-variant"><?= e($det['descripcion']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= (int)$det['cantidad'] ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$det['precio_unitario'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm font-medium text-right tabular-nums"><?= number_format((float)$det['total_linea'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-secondary"><?= e($det['atributos_extra']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface-variant">
                Columna JSON <span class="font-mono text-mono-sm text-light-on-surface">datos_adicionales</span> en MySQL
              </span>
              <pre class="bg-light-inverse-surface text-light-inverse-on-surface font-mono text-mono-sm p-gutter-lg rounded overflow-x-auto"><?= e(json_encode($fac['datos_adicionales_decodificados'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
            </div>
          </div>
        <?php endif; ?>
      </section>

      <!-- Zone 3: 4. Consulta Agregada + 5. Búsqueda Semiestructurada JSON -->
      <section class="grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-stretch">
        <!-- 4. Consulta Agregada por Proveedor y Moneda -->
        <article class="lg:col-span-7 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <header class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-title-md text-light-on-surface">
              4. Consulta Agregada por Proveedor y Moneda (GROUP BY)
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Consolidado de facturación agrupado por RIF, razón social y divisa.
            </p>
          </header>

          <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
            <table class="w-full border-collapse text-left">
              <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
                <tr>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">RIF Proveedor</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Nombre</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Moneda</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Facturas</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Subtotal</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Descuentos</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">IVA</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total Facturado</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-light-outline-variant">
                <?php if (empty($resumenProveedores)): ?>
                  <tr>
                    <td colspan="8" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      Sin datos agregados aún.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($resumenProveedores as $row): ?>
                    <tr class="hover:bg-light-surface-container-low">
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-light-on-surface"><?= e($row['proveedor_rif']) ?></td>
                      <td class="px-gutter-md py-gutter-md font-body text-body-sm text-light-on-surface"><?= e($row['proveedor_nombre']) ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-light-on-surface-variant"><?= e($row['moneda']) ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-right tabular-nums"><?= (int)$row['total_facturas'] ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$row['total_subtotal'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$row['total_descuento'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm text-right tabular-nums"><?= number_format((float)$row['total_iva'], 2) ?></td>
                      <td class="px-gutter-md py-gutter-md font-mono text-mono-sm font-medium text-right tabular-nums"><?= number_format((float)$row['total_facturado'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </article>

        <!-- Búsqueda Semiestructurada en Metadatos JSON -->
        <article class="lg:col-span-5 h-full bg-light-surface-container-lowest border border-light-outline-variant rounded-md p-gutter-xl flex flex-col gap-gutter-lg">
          <header class="flex flex-col gap-gutter-xs">
            <h2 class="font-headline text-title-md text-light-on-surface">
              5. Búsqueda Semiestructurada en Metadatos JSON
            </h2>
            <p class="font-body text-body-sm text-light-on-surface-variant">
              Consulta directa sobre claves internas de la columna JSON.
            </p>
          </header>

          <form method="GET" action="index.php" class="flex flex-col gap-gutter-md">
            <?php if ($filtroMoneda !== ''): ?>
              <input type="hidden" name="moneda" value="<?= e($filtroMoneda) ?>">
            <?php endif; ?>
            <?php if ($filtroFirma !== ''): ?>
              <input type="hidden" name="firma" value="<?= e($filtroFirma) ?>">
            <?php endif; ?>
            <?php if ($filtroCodigo !== ''): ?>
              <input type="hidden" name="codigo" value="<?= e($filtroCodigo) ?>">
            <?php endif; ?>

            <label class="flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface">Algoritmo de firma ($.firma_electronica.algoritmo)</span>
              <div class="relative flex items-center">
                <span class="material-symbols-outlined absolute left-gutter-md text-light-on-surface-variant text-title-md pointer-events-none" aria-hidden="true">key</span>
                <input name="algoritmo" type="text" value="<?= e($filtroAlgoritmo) ?>" placeholder="Ej: RSA-SHA256" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest pl-10 pr-gutter-md py-gutter-sm font-mono text-mono-md text-light-on-surface placeholder:text-light-on-surface-variant focus:border-light-primary focus:ring-1 focus:ring-light-primary">
              </div>
            </label>

            <label class="flex flex-col gap-gutter-xs">
              <span class="font-body text-label-md text-light-on-surface">Descripción proveedor ($.proveedor_descripcion)</span>
              <input name="desc_prov" type="text" value="<?= e($filtroDescProv) ?>" placeholder="Ej: electrodomesticos" class="w-full rounded border border-light-outline-variant bg-light-surface-container-lowest px-gutter-md py-gutter-sm font-body text-body-md text-light-on-surface placeholder:text-light-on-surface-variant focus:border-light-primary focus:ring-1 focus:ring-light-primary">
            </label>

            <div class="flex justify-end gap-gutter-sm">
              <?php if ($filtroAlgoritmo !== '' || $filtroDescProv !== ''): ?>
                <a href="<?= e(buildQueryUrl(['algoritmo' => null, 'desc_prov' => null])) ?>" class="inline-flex items-center justify-center px-gutter-md py-gutter-sm rounded bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-body text-label-lg hover:bg-light-surface-container transition-colors duration-state-change ease-state-change">
                  <span>Limpiar</span>
                </a>
              <?php endif; ?>
              <button type="submit" class="inline-flex items-center justify-center gap-gutter-xs px-gutter-lg py-gutter-sm rounded bg-light-primary text-light-on-primary font-body text-label-lg hover:bg-light-primary-container transition-colors duration-state-change ease-state-change">
                <span class="material-symbols-outlined text-title-md" aria-hidden="true">search</span>
                <span>Buscar en JSON</span>
              </button>
            </div>
          </form>

          <div class="w-full overflow-x-auto border border-light-outline-variant rounded-md bg-light-surface-container-lowest">
            <table class="w-full border-collapse text-left">
              <thead class="bg-light-surface-container-low border-b border-light-outline-variant">
                <tr>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">N° Factura</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Algoritmo</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant">Firmado Por</th>
                  <th scope="col" class="px-gutter-md py-gutter-sm font-body text-label-md text-light-on-surface-variant text-right">Total</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-light-outline-variant">
                <?php if (empty($resultadosJsonMeta)): ?>
                  <tr>
                    <td colspan="4" class="px-gutter-md py-gutter-lg text-center font-body text-body-sm text-light-on-surface-variant">
                      No se encontraron facturas para los criterios JSON ingresados.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($resultadosJsonMeta as $jm): ?>
                    <tr class="hover:bg-light-surface-container-low">
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-on-surface"><?= e($jm['numero_factura']) ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-light-secondary"><?= e($jm['algoritmo_firma'] ?: '—') ?></td>
                      <td class="px-gutter-md py-gutter-sm font-body text-body-sm text-light-on-surface-variant"><?= e($jm['firmado_por'] ?: '—') ?></td>
                      <td class="px-gutter-md py-gutter-sm font-mono text-mono-sm text-right tabular-nums"><?= e($jm['moneda']) ?> <?= number_format((float)$jm['total'], 2) ?></td>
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
