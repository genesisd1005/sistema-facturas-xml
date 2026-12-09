<?php

require_once __DIR__ . '/../config/database.php';

class FacturaProcessor
{
    private const MAX_XML_BYTES = 2097152; 

    private string $xsdPath;
    private PDO $pdo;

    public function __construct(string $xsdPath, ?PDO $pdo = null)
    {
        $this->xsdPath = $xsdPath;
        $this->pdo = $pdo ?? Database::getConnection();
    }

    // Valida un XML de factura 
    
    public function procesar(string $xmlPath, string $outputJsonDir): array
    {
        if (!is_file($xmlPath)) {
            return ['exito' => false, 'mensaje' => 'Archivo XML no encontrado.'];
        }

        $size = filesize($xmlPath);
        if ($size === false || $size === 0) {
            return ['exito' => false, 'mensaje' => 'El archivo XML está vacío o no se pudo leer.'];
        }
        if ($size > self::MAX_XML_BYTES) {
            return ['exito' => false, 'mensaje' => 'El archivo XML excede el tamaño máximo permitido (2 MB).'];
        }

        $rawXml = file_get_contents($xmlPath);
        if ($rawXml === false || trim($rawXml) === '') {
            return ['exito' => false, 'mensaje' => 'No fue posible leer el contenido del XML.'];
        }

        // Protección contra XXE 
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $rawXml) === 1) {
            return [
                'exito'   => false,
                'mensaje' => 'Documento RECHAZADO por seguridad: no se permiten declaraciones DOCTYPE ni entidades XML externas.',
                'errores' => ['Se detectó una declaración DOCTYPE o ENTITY potencialmente insegura.'],
            ];
        }

        // Validación XML contra XSD 
        $prevUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        libxml_set_external_entity_loader(static fn () => null);

        try {
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;

            if (!$dom->loadXML($rawXml, LIBXML_NONET | LIBXML_NOCDATA)) {
                $errores = $this->obtenerErroresLibxml();
                return [
                    'exito'   => false,
                    'mensaje' => 'Documento RECHAZADO: XML mal formado.',
                    'errores' => $errores ?: ['Sintaxis XML inválida.'],
                ];
            }

            $xsdSource = is_file($this->xsdPath) ? file_get_contents($this->xsdPath) : false;
            if ($xsdSource === false) {
                return [
                    'exito'   => false,
                    'mensaje' => 'No se pudo leer el esquema XSD de validación.',
                ];
            }

            if (!$dom->schemaValidateSource($xsdSource)) {
                $errores = $this->obtenerErroresLibxml();
                return [
                    'exito'   => false,
                    'mensaje' => 'Documento RECHAZADO: No cumple con el esquema XSD.',
                    'errores' => $errores,
                ];
            }

            // Parseo
            $xml = simplexml_load_string($rawXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($xml === false) {
                $errores = $this->obtenerErroresLibxml();
                return [
                    'exito'   => false,
                    'mensaje' => 'No se pudo interpretar el XML con SimpleXML.',
                    'errores' => $errores,
                ];
            }
        } finally {
            libxml_set_external_entity_loader(null);
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }

        // Extracción de datos obligatorios y opcionales
        $numFactura     = trim((string)$xml->metadatos->numeroDeFactura);
        $fechaEmision   = trim((string)$xml->metadatos->fechaDeEmision);
        $moneda         = trim((string)$xml->metadatos->moneda);

        $rifProveedor   = trim((string)$xml->proveedor->rif);
        $nombreProv     = trim((string)$xml->proveedor->nombre);
        $ubicacionProv  = trim((string)$xml->proveedor->ubicacion);
        $descProveedor  = isset($xml->proveedor->descripcion) ? trim((string)$xml->proveedor->descripcion) : '';
        $descProveedor  = $descProveedor !== '' ? $descProveedor : null;

        $rifReceptor    = trim((string)$xml->receptor->rif);
        $nombreRecep    = trim((string)$xml->receptor->nombre);
        $ubicacionRecep = trim((string)$xml->receptor->ubicacion);

        $subtotal       = round((float)$xml->totales->subtotal, 2);
        $descuento      = round((float)$xml->totales->descuento, 2);
        $ivaPorcentaje  = round((float)$xml->totales->ivaPorcentaje, 2);
        $iva            = round((float)$xml->totales->iva, 2);
        $total          = round((float)$xml->totales->total, 2);

        $firmaElectronica = null;
        if (isset($xml->firmaElectronica)) {
            $firmaElectronica = [
                'algoritmo'      => trim((string)$xml->firmaElectronica->algoritmo),
                'hash_documento' => trim((string)$xml->firmaElectronica->hashDocumento),
                'sello_digital'  => trim((string)$xml->firmaElectronica->selloDigital),
                'firmado_por'    => trim((string)$xml->firmaElectronica->firmadoPor),
                'fecha_firma'    => trim((string)$xml->firmaElectronica->fechaFirma),
            ];
        }

        // Validaciones de negocio o consistencia 
        $erroresNegocio = $this->validarReglasNegocio($numFactura, $xml, $subtotal, $descuento, $ivaPorcentaje, $iva, $total);
        if (!empty($erroresNegocio)) {
            return [
                'exito'   => false,
                'mensaje' => 'Documento RECHAZADO: Incumple validaciones de negocio o consistencia.',
                'errores' => $erroresNegocio,
            ];
        }

        $itemsArray = [];
        $codigosProductos = [];
        $opsConDescripcion = 0;

        foreach ($xml->operaciones->operacion as $op) {
            $codigo       = trim((string)$op->codigo);
            $nombreProd   = trim((string)$op->nombreProducto);
            $descExtra    = isset($op->descripcion) ? trim((string)$op->descripcion) : '';
            $descExtraVal = $descExtra !== '' ? $descExtra : null;
            $cantidad     = (int)$op->cantidad;
            $precioUnidad = round((float)$op->precioUnidad, 2);
            $totalLinea   = round((float)$op->totalLinea, 2);

            if ($descExtraVal !== null) {
                $opsConDescripcion++;
            }

            $codigosProductos[] = $codigo;
            $itemsArray[] = [
                'codigo'          => $codigo,
                'nombre_producto' => $nombreProd,
                'descripcion'     => $descExtraVal,
                'cantidad'        => $cantidad,
                'precio_unitario' => $precioUnidad,
                'total_linea'     => $totalLinea,
            ];
        }

        $exportadoEn = date('c');
        $datosAdicionales = [
            'proveedor_descripcion'         => $descProveedor,
            'tiene_firma'                   => $firmaElectronica !== null,
            'firma_electronica'             => $firmaElectronica,
            'cantidad_items'                => count($itemsArray),
            'operaciones_con_descripcion'   => $opsConDescripcion,
            'codigos_productos'             => array_values(array_unique($codigosProductos)),
            'exportado_en'                  => $exportadoEn,
        ];

        // Persistencia híbrida en MySQL con Transacción
        try {
            $stmtExiste = $this->pdo->prepare('SELECT id FROM facturas WHERE numero_factura = :num LIMIT 1');
            $stmtExiste->execute([':num' => $numFactura]);
            if ($stmtExiste->fetchColumn() !== false) {
                return [
                    'exito'   => false,
                    'mensaje' => "La factura $numFactura ya se encuentra registrada en la base de datos.",
                    'errores' => ['Número de factura duplicado (violación de unicidad).'],
                ];
            }

            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare("
                INSERT INTO facturas (
                    numero_factura, fecha_emision, moneda,
                    proveedor_rif, proveedor_nombre, proveedor_ubicacion,
                    receptor_rif, receptor_nombre, receptor_ubicacion,
                    subtotal, descuento, iva_porcentaje, impuesto, total,
                    datos_adicionales
                ) VALUES (
                    :num, :fecha, :moneda,
                    :rif, :nombre, :ubic,
                    :rec_rif, :rec_nombre, :rec_ubic,
                    :sub, :desc, :iva_pct, :imp, :tot,
                    :datos_json
                )
            ");
            $stmt->execute([
                ':num'        => $numFactura,
                ':fecha'      => $fechaEmision,
                ':moneda'     => $moneda,
                ':rif'        => $rifProveedor,
                ':nombre'     => $nombreProv,
                ':ubic'       => $ubicacionProv,
                ':rec_rif'    => $rifReceptor,
                ':rec_nombre' => $nombreRecep,
                ':rec_ubic'   => $ubicacionRecep,
                ':sub'        => $subtotal,
                ':desc'       => $descuento,
                ':iva_pct'    => $ivaPorcentaje,
                ':imp'        => $iva,
                ':tot'        => $total,
                ':datos_json' => json_encode($datosAdicionales, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);

            $facturaId = (int)$this->pdo->lastInsertId();

            $stmtDetalle = $this->pdo->prepare("
                INSERT INTO factura_detalles (
                    factura_id, codigo_producto, nombre_producto, descripcion,
                    cantidad, precio_unitario, total_linea, atributos_extra
                ) VALUES (
                    :fid, :cod, :nom_prod, :desc,
                    :cant, :precio, :tot, :attrs
                )
            ");

            foreach ($itemsArray as $item) {
                $descCombinada = $item['descripcion'] !== null
                    ? $item['nombre_producto'] . ' (' . $item['descripcion'] . ')'
                    : $item['nombre_producto'];

                $atributosExtra = [
                    'tiene_descripcion_adicional' => $item['descripcion'] !== null,
                    'descripcion_adicional'       => $item['descripcion'],
                ];

                $stmtDetalle->execute([
                    ':fid'      => $facturaId,
                    ':cod'      => $item['codigo'],
                    ':nom_prod' => $item['nombre_producto'],
                    ':desc'     => $descCombinada,
                    ':cant'     => $item['cantidad'],
                    ':precio'   => $item['precio_unitario'],
                    ':tot'      => $item['total_linea'],
                    ':attrs'    => json_encode($atributosExtra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }

            // Transformación y exportación a JSON 
            $estructuraJson = [
                'id_interno'     => $facturaId,
                'numero_factura' => $numFactura,
                'fecha_emision'  => $fechaEmision,
                'moneda'         => $moneda,
                'proveedor'      => [
                    'rif'         => $rifProveedor,
                    'nombre'      => $nombreProv,
                    'ubicacion'   => $ubicacionProv,
                    'descripcion' => $descProveedor,
                ],
                'receptor'       => [
                    'rif'       => $rifReceptor,
                    'nombre'    => $nombreRecep,
                    'ubicacion' => $ubicacionRecep,
                ],
                'operaciones'    => $itemsArray,
                'totales'        => [
                    'subtotal'       => $subtotal,
                    'descuento'      => $descuento,
                    'iva_porcentaje' => $ivaPorcentaje,
                    'iva'            => $iva,
                    'total'          => $total,
                ],
                'firma_electronica' => $firmaElectronica,
                'exportado_en'      => $exportadoEn,
            ];

            if (!is_dir($outputJsonDir) && !mkdir($outputJsonDir, 0775, true) && !is_dir($outputJsonDir)) {
                $this->pdo->rollBack();
                return ['exito' => false, 'mensaje' => 'No se pudo crear el directorio de salida JSON.'];
            }

            $nombreSeguro = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($numFactura));
            $dirReal = realpath($outputJsonDir);
            if ($dirReal === false || $nombreSeguro === '' || $nombreSeguro === '.' || $nombreSeguro === '..') {
                $this->pdo->rollBack();
                return ['exito' => false, 'mensaje' => 'Ruta de salida inválida para el archivo JSON.'];
            }

            $jsonFilePath = $dirReal . DIRECTORY_SEPARATOR . $nombreSeguro . '.json';
            $jsonContenido = json_encode($estructuraJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            if (file_put_contents($jsonFilePath, $jsonContenido) === false) {
                $this->pdo->rollBack();
                return ['exito' => false, 'mensaje' => 'No se pudo escribir el archivo JSON exportado.'];
            }

            $this->pdo->commit();

            return [
                'exito'        => true,
                'mensaje'      => "Factura $numFactura validada (XSD), registrada en MySQL y exportada a JSON.",
                'factura_id'   => $facturaId,
                'archivo_json' => $jsonFilePath,
                'datos_json'   => $estructuraJson,
            ];
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e->getCode() === '23000') {
                return [
                    'exito'   => false,
                    'mensaje' => "La factura $numFactura ya existe en la base de datos.",
                ];
            }
            return [
                'exito'   => false,
                'mensaje' => 'Error al persistir la factura en base de datos.',
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return [
                'exito'   => false,
                'mensaje' => 'Error inesperado durante el procesamiento de la factura.',
            ];
        }
    }

    // Consulta 1 Lista facturas por moneda, firma en JSON o código de producto dentro del JSON 
     
    public function listarFacturas(?string $moneda = null, ?bool $soloConFirma = null, ?string $codigoProducto = null): array
    {
        $sql = "
            SELECT
                id,
                numero_factura,
                fecha_emision,
                moneda,
                proveedor_rif,
                proveedor_nombre,
                subtotal,
                descuento,
                iva_porcentaje,
                impuesto,
                total,
                JSON_UNQUOTE(JSON_EXTRACT(datos_adicionales, '$.tiene_firma')) AS tiene_firma,
                datos_adicionales->>'$.firma_electronica.algoritmo' AS algoritmo_firma,
                JSON_EXTRACT(datos_adicionales, '$.codigos_productos') AS codigos_productos
            FROM facturas
            WHERE 1=1
        ";
        $params = [];

        if ($moneda !== null && $moneda !== '') {
            $sql .= ' AND moneda = :moneda';
            $params[':moneda'] = $moneda;
        }

        if ($soloConFirma === true) {
            $sql .= " AND JSON_EXTRACT(datos_adicionales, '$.tiene_firma') = true";
        } elseif ($soloConFirma === false) {
            $sql .= " AND (JSON_EXTRACT(datos_adicionales, '$.tiene_firma') = false OR datos_adicionales IS NULL)";
        }

        if ($codigoProducto !== null && $codigoProducto !== '') {
            $sql .= " AND JSON_CONTAINS(datos_adicionales, JSON_QUOTE(:codigo_prod), '$.codigos_productos')";
            $params[':codigo_prod'] = $codigoProducto;
        }

        $sql .= ' ORDER BY id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // Consulta 2 Obtiene lo importante de una factura y todas sus detalles
     
    public function obtenerDetalleFactura(int $facturaId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM facturas WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $facturaId]);
        $cabecera = $stmt->fetch();

        if ($cabecera === false) {
            return null;
        }

        $stmtDet = $this->pdo->prepare("
            SELECT id, codigo_producto, nombre_producto, descripcion, cantidad, precio_unitario, total_linea, atributos_extra
            FROM factura_detalles
            WHERE factura_id = :fid
            ORDER BY id ASC
        ");
        $stmtDet->execute([':fid' => $facturaId]);
        $detalles = $stmtDet->fetchAll();

        $cabecera['datos_adicionales_decodificados'] = !empty($cabecera['datos_adicionales'])
            ? json_decode((string)$cabecera['datos_adicionales'], true)
            : null;

        foreach ($detalles as &$det) {
            $det['atributos_extra_decodificados'] = !empty($det['atributos_extra'])
                ? json_decode((string)$det['atributos_extra'], true)
                : null;
        }

        return [
            'factura'  => $cabecera,
            'detalles' => $detalles,
        ];
    }

    // Consulta 3 Totales facturados por proveedor y moneda.
     
    public function resumenPorProveedor(): array
    {
        $stmt = $this->pdo->query("
            SELECT
                proveedor_rif,
                proveedor_nombre,
                moneda,
                COUNT(*) AS total_facturas,
                SUM(subtotal) AS total_subtotal,
                SUM(descuento) AS total_descuento,
                SUM(impuesto) AS total_iva,
                SUM(total) AS total_facturado
            FROM facturas
            GROUP BY proveedor_rif, proveedor_nombre, moneda
            ORDER BY total_facturado DESC
        ");
        return $stmt->fetchAll();
    }

    // Consulta 4 Busca facturas por firma o descripción de proveedor dentro del JSON.
     
    public function buscarPorMetadataJson(?string $algoritmoFirma = null, ?string $textoProveedorDesc = null): array
    {
        $sql = "
            SELECT
                id,
                numero_factura,
                fecha_emision,
                moneda,
                proveedor_nombre,
                total,
                datos_adicionales->>'$.proveedor_descripcion' AS proveedor_descripcion,
                datos_adicionales->>'$.firma_electronica.algoritmo' AS algoritmo_firma,
                datos_adicionales->>'$.firma_electronica.firmado_por' AS firmado_por
            FROM facturas
            WHERE datos_adicionales IS NOT NULL
        ";
        $params = [];

        if ($algoritmoFirma !== null && $algoritmoFirma !== '') {
            $sql .= " AND datos_adicionales->>'$.firma_electronica.algoritmo' = :algoritmo";
            $params[':algoritmo'] = $algoritmoFirma;
        }

        if ($textoProveedorDesc !== null && $textoProveedorDesc !== '') {
            $sql .= " AND LOWER(COALESCE(datos_adicionales->>'$.proveedor_descripcion', '')) LIKE LOWER(:desc_texto)";
            $params[':desc_texto'] = '%' . $textoProveedorDesc . '%';
        }

        $sql .= ' ORDER BY id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // Exportacion de factura 
    public function exportarFacturaXml(int $facturaId): ?string
    {
        $registro = $this->obtenerDetalleFactura($facturaId);
        if ($registro === null) {
            return null;
        }

        $f = $registro['factura'];
        $extras = $registro['datos_adicionales_decodificados'] ?? [];

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $addTextNode = static function (DOMElement $parent, string $name, string $value) use ($dom): void {
            $el = $dom->createElement($name);
            $el->appendChild($dom->createTextNode($value));
            $parent->appendChild($el);
        };

        $root = $dom->createElement('factura');
        $dom->appendChild($root);

        $metadatos = $dom->createElement('metadatos');
        $addTextNode($metadatos, 'numeroDeFactura', (string)$f['numero_factura']);
        $addTextNode($metadatos, 'fechaDeEmision', (string)$f['fecha_emision']);
        $addTextNode($metadatos, 'moneda', (string)$f['moneda']);
        $root->appendChild($metadatos);

        $proveedor = $dom->createElement('proveedor');
        $addTextNode($proveedor, 'nombre', (string)$f['proveedor_nombre']);
        $addTextNode($proveedor, 'ubicacion', (string)$f['proveedor_ubicacion']);
        $addTextNode($proveedor, 'rif', (string)$f['proveedor_rif']);
        if (!empty($extras['proveedor_descripcion'])) {
            $addTextNode($proveedor, 'descripcion', (string)$extras['proveedor_descripcion']);
        }
        $root->appendChild($proveedor);

        $receptor = $dom->createElement('receptor');
        $addTextNode($receptor, 'nombre', (string)$f['receptor_nombre']);
        $addTextNode($receptor, 'rif', (string)$f['receptor_rif']);
        $addTextNode($receptor, 'ubicacion', (string)$f['receptor_ubicacion']);
        $root->appendChild($receptor);

        $operaciones = $dom->createElement('operaciones');
        foreach ($registro['detalles'] as $det) {
            $op = $dom->createElement('operacion');
            $addTextNode($op, 'codigo', (string)$det['codigo_producto']);
            $addTextNode($op, 'nombreProducto', (string)$det['nombre_producto']);
            $addTextNode($op, 'cantidad', (string)(int)$det['cantidad']);

            $detAttrs = $det['atributos_extra_decodificados'] ?? [];
            if (!empty($detAttrs['descripcion_adicional'])) {
                $addTextNode($op, 'descripcion', (string)$detAttrs['descripcion_adicional']);
            }

            $addTextNode($op, 'precioUnidad', number_format((float)$det['precio_unitario'], 2, '.', ''));
            $addTextNode($op, 'totalLinea', number_format((float)$det['total_linea'], 2, '.', ''));
            $operaciones->appendChild($op);
        }
        $root->appendChild($operaciones);

        $totales = $dom->createElement('totales');
        $addTextNode($totales, 'subtotal', number_format((float)$f['subtotal'], 2, '.', ''));
        $addTextNode($totales, 'descuento', number_format((float)$f['descuento'], 2, '.', ''));
        $addTextNode($totales, 'ivaPorcentaje', number_format((float)$f['iva_porcentaje'], 2, '.', ''));
        $addTextNode($totales, 'iva', number_format((float)$f['impuesto'], 2, '.', ''));
        $addTextNode($totales, 'total', number_format((float)$f['total'], 2, '.', ''));
        $root->appendChild($totales);

        if (!empty($extras['firma_electronica']) && is_array($extras['firma_electronica'])) {
            $fe = $extras['firma_electronica'];
            $firmaNode = $dom->createElement('firmaElectronica');
            $addTextNode($firmaNode, 'algoritmo', (string)($fe['algoritmo'] ?? ''));
            $addTextNode($firmaNode, 'hashDocumento', (string)($fe['hash_documento'] ?? ''));
            $addTextNode($firmaNode, 'selloDigital', (string)($fe['sello_digital'] ?? ''));
            $addTextNode($firmaNode, 'firmadoPor', (string)($fe['firmado_por'] ?? ''));
            $addTextNode($firmaNode, 'fechaFirma', (string)($fe['fecha_firma'] ?? ''));
            $root->appendChild($firmaNode);
        }

        return $dom->saveXML() ?: null;
    }

    private function validarReglasNegocio(
        string $numFactura,
        SimpleXMLElement $xml,
        float $subtotal,
        float $descuento,
        float $ivaPorcentaje,
        float $iva,
        float $total
    ): array {
        $errores = [];

        if (preg_match('/^[A-Za-z0-9._-]+$/', $numFactura) !== 1 || str_contains($numFactura, '..')) {
            $errores[] = 'numeroDeFactura contiene caracteres no permitidos para identificador seguro (use letras, números, guiones o puntos).';
        }

        $sumaLineas = 0.0;
        $idx = 1;
        foreach ($xml->operaciones->operacion as $op) {
            $cantidad = (int)$op->cantidad;
            $precio = round((float)$op->precioUnidad, 2);
            $linea = round((float)$op->totalLinea, 2);
            $calculado = round($cantidad * $precio, 2);

            if (abs($calculado - $linea) > 0.01) {
                $errores[] = sprintf(
                    'Operación #%d (%s): totalLinea (%.2f) no coincide con cantidad * precioUnidad (%.2f).',
                    $idx,
                    trim((string)$op->codigo),
                    $linea,
                    $calculado
                );
            }
            $sumaLineas = round($sumaLineas + $linea, 2);
            $idx++;
        }

        if (abs($sumaLineas - $subtotal) > 0.01) {
            $errores[] = sprintf(
                'El subtotal (%.2f) no coincide con la suma de líneas (%.2f).',
                $subtotal,
                $sumaLineas
            );
        }

        if ($descuento > $subtotal) {
            $errores[] = sprintf(
                'El descuento (%.2f) no puede ser mayor que el subtotal (%.2f).',
                $descuento,
                $subtotal
            );
        }

        $baseImponible = round($subtotal - $descuento, 2);
        $ivaEsperado = round($baseImponible * ($ivaPorcentaje / 100), 2);
        if (abs($ivaEsperado - $iva) > 0.02) {
            $errores[] = sprintf(
                'El IVA (%.2f) no coincide con %.2f%% sobre la base imponible %.2f (esperado %.2f).',
                $iva,
                $ivaPorcentaje,
                $baseImponible,
                $ivaEsperado
            );
        }

        $totalEsperado = round($baseImponible + $iva, 2);
        if (abs($totalEsperado - $total) > 0.02) {
            $errores[] = sprintf(
                'El total (%.2f) no coincide con subtotal - descuento + iva (esperado %.2f).',
                $total,
                $totalEsperado
            );
        }

        return $errores;
    }

    private function obtenerErroresLibxml(): array
    {
        $errores = [];
        foreach (libxml_get_errors() as $error) {
            $errores[] = sprintf('Línea %d: %s', $error->line, trim($error->message));
        }
        return $errores;
    }
}
