<?php

require_once __DIR__ . '/../src/FacturaProcessor.php';

$rootDir   = dirname(__DIR__);
$xsdPath   = $rootDir . '/schemas/factura.xsd';
$outputDir = $rootDir . '/output';

$pdo = Database::getConnection();

// Limpiar registros previos de las facturas de prueba para ejecución 
$numerosPrueba = ['FAC-2026-0001', 'FAC-2026-0052', 'FAC-2026-LIM-01'];
$placeholders = implode(',', array_fill(0, count($numerosPrueba), '?'));
$stmtDel = $pdo->prepare("DELETE FROM facturas WHERE numero_factura IN ($placeholders)");
$stmtDel->execute($numerosPrueba);

$processor = new FacturaProcessor($xsdPath, $pdo);

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $nombrePrueba, string $detalle = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] $nombrePrueba" . ($detalle !== '' ? " -> $detalle" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $nombrePrueba" . ($detalle !== '' ? " -> $detalle" : '') . PHP_EOL;
    }
}

// Caso válido estándar
$resValida = $processor->procesar($rootDir . '/data/factura_valida.xml', $outputDir);
assertTrue(
    $resValida['exito'] === true && is_file($resValida['archivo_json'] ?? ''),
    '1. Caso válido (factura_valida.xml)',
    $resValida['mensaje'] ?? ''
);

// Caso válido con firma 
$resFirmada = $processor->procesar($rootDir . '/data/factura_valida_firmada.xml', $outputDir);
assertTrue(
    $resFirmada['exito'] === true
        && ($resFirmada['datos_json']['firma_electronica']['algoritmo'] ?? null) === 'RSA-SHA256'
        && array_key_exists('descripcion', $resFirmada['datos_json']['operaciones'][1])
        && $resFirmada['datos_json']['operaciones'][1]['descripcion'] === null,
    '2. Caso válido con firma electrónica y campo opcional nulo',
    $resFirmada['mensaje'] ?? ''
);

// Caso límite 
$resLimite = $processor->procesar($rootDir . '/data/factura_limite.xml', $outputDir);
assertTrue(
    $resLimite['exito'] === true
        && ($resLimite['datos_json']['moneda'] ?? '') === 'EUR'
        && (float)($resLimite['datos_json']['totales']['total'] ?? 0) === 0.01
        && array_key_exists('descripcion', $resLimite['datos_json']['proveedor'])
        && $resLimite['datos_json']['proveedor']['descripcion'] === null
        && array_key_exists('firma_electronica', $resLimite['datos_json'])
        && $resLimite['datos_json']['firma_electronica'] === null,
    '3. Caso límite mínimo (factura_limite.xml)',
    $resLimite['mensaje'] ?? ''
);

// Caso inválido por XSD
$resInvalida = $processor->procesar($rootDir . '/data/factura_invalida.xml', $outputDir);
assertTrue(
    $resInvalida['exito'] === false && !empty($resInvalida['errores']),
    '4. Caso inválido XSD (factura_invalida.xml)',
    $resInvalida['mensaje'] ?? ''
);

// Caso inválido por fallo de validación de negocio
$resInconsistente = $processor->procesar($rootDir . '/data/factura_inconsistente.xml', $outputDir);
assertTrue(
    $resInconsistente['exito'] === false && count($resInconsistente['errores'] ?? []) >= 2,
    '5. Caso inválido aritmético (factura_inconsistente.xml)',
    $resInconsistente['mensaje'] ?? ''
);

// Caso de seguridad XXE / DOCTYPE
$resXxe = $processor->procesar($rootDir . '/data/factura_xxe_invalida.xml', $outputDir);
assertTrue(
    $resXxe['exito'] === false && str_contains($resXxe['mensaje'] ?? '', 'seguridad'),
    '6. Bloqueo de ataque XML externo / XXE (factura_xxe_invalida.xml)',
    $resXxe['mensaje'] ?? ''
);

// Caso de factura duplicada
$resDuplicada = $processor->procesar($rootDir . '/data/factura_valida.xml', $outputDir);
assertTrue(
    $resDuplicada['exito'] === false && str_contains($resDuplicada['mensaje'] ?? '', 'ya se encuentra registrada'),
    '7. Control de factura duplicada',
    $resDuplicada['mensaje'] ?? ''
);

// Consultas en MySQL 
$todas = $processor->listarFacturas();
assertTrue(count($todas) >= 3, '8a. Consulta listarFacturas()', count($todas) . ' registros');

$soloEur = $processor->listarFacturas('EUR');
$numerosEur = array_column($soloEur, 'numero_factura');
$todasEur = !empty($soloEur) && count(array_filter($soloEur, static fn ($r) => $r['moneda'] !== 'EUR')) === 0;
assertTrue(
    $todasEur && in_array('FAC-2026-LIM-01', $numerosEur, true),
    '8b. Consulta filtrada por moneda EUR',
    count($soloEur) . ' registros EUR'
);

$soloFirmadas = $processor->listarFacturas(null, true);
assertTrue(
    count($soloFirmadas) >= 1 && $soloFirmadas[0]['numero_factura'] === 'FAC-2026-0052',
    '8c. Consulta semiestructurada JSON (tiene_firma = true)'
);

$porCodigoJson = $processor->listarFacturas(null, null, 'ELEC-101');
assertTrue(
    count($porCodigoJson) >= 1 && $porCodigoJson[0]['numero_factura'] === 'FAC-2026-0001',
    '8d. Consulta semiestructurada JSON_CONTAINS (ELEC-101)'
);

$detalle = $processor->obtenerDetalleFactura((int)$resValida['factura_id']);
assertTrue(
    $detalle !== null
        && (float)$detalle['factura']['descuento'] === 50.00
        && count($detalle['detalles']) === 2,
    '8e. Consulta JOIN obtenerDetalleFactura() con descuento persistido'
);

$resumen = $processor->resumenPorProveedor();
assertTrue(count($resumen) >= 3, '8f. Consulta agregada resumenPorProveedor()');

$metaJson = $processor->buscarPorMetadataJson('RSA-SHA256', 'soporte');
assertTrue(
    count($metaJson) >= 1 && $metaJson[0]['numero_factura'] === 'FAC-2026-0052',
    '8g. Consulta semiestructurada buscarPorMetadataJson()'
);

// Transformación y exportación de factura
$xmlReconstruido = $processor->exportarFacturaXml((int)$resFirmada['factura_id']);
$domCheck = new DOMDocument();
$xmlValido = $xmlReconstruido !== null && $domCheck->loadXML($xmlReconstruido) && $domCheck->schemaValidate($xsdPath);
assertTrue($xmlValido, '9. Exportación MySQL/JSON -> XML válido contra XSD');

echo PHP_EOL . "Resumen: $passed pasaron, $failed fallaron." . PHP_EOL;
exit($failed > 0 ? 1 : 0);
