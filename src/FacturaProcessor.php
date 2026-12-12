<?php
declare(strict_types=1);

namespace FacturacionB2B;

use DOMDocument;
use LibXMLError;
use PDO;
use PDOException;
use RuntimeException;
use SimpleXMLElement;

class FacturaProcessor
{
    private const MAX_XML_BYTES = 2097152; // 2 MB máximo

    private PDO $pdo;
    private string $rutaXsd;
    private string $rifEmpresaReceptora;

    public function __construct(PDO $pdo, string $rutaXsd, string $rifEmpresaReceptora)
    {
        $this->pdo = $pdo;
        $this->rutaXsd = $rutaXsd;
        $this->rifEmpresaReceptora = strtoupper(trim($rifEmpresaReceptora));

        if ($this->rifEmpresaReceptora === '') {
            throw new RuntimeException('RIF_EMPRESA_RECEPTORA no está configurado en .env.');
        }

        if (!is_file($this->rutaXsd) || !is_readable($this->rutaXsd)) {
            throw new RuntimeException("No se encontró el esquema XSD en: {$this->rutaXsd}");
        }
    }

    public static function crearConexionMySQL(): PDO
    {
        $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $port = $_ENV['DB_PORT'] ?? '3306';
        $db   = $_ENV['DB_NAME'] ?? 'facturacion_electronica';
        $user = $_ENV['DB_USER'] ?? 'root';
        $pass = $_ENV['DB_PASS'] ?? '';

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";

        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /**
     * Valida archivo XML (tamaño, XXE, XSD, receptor, firma y aritmetica) y guarda en MySQL.
     
     */
    public function procesarArchivoXml(string $rutaXml): array
    {
        if (!is_file($rutaXml) || !is_readable($rutaXml)) {
            return $this->respuestaError(["No se puede leer el archivo XML: {$rutaXml}"]);
        }

        $tamano = filesize($rutaXml);
        if ($tamano === false || $tamano === 0) {
            return $this->respuestaError(['El archivo XML está vacío.']);
        }
        if ($tamano > self::MAX_XML_BYTES) {
            return $this->respuestaError(['El archivo XML excede el tamaño máximo permitido (2 MB).']);
        }

        $contenidoXml = file_get_contents($rutaXml);
        if ($contenidoXml === false || trim($contenidoXml) === '') {
            return $this->respuestaError(['No fue posible leer el contenido del XML.']);
        }

        return $this->procesarXmlString($contenidoXml);
    }

    
    public function procesarXmlString(string $contenidoXml): array
    {
        // 0. Proteccoón  contra XXE 
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $contenidoXml) === 1) {
            return $this->respuestaError([
                'Documento rechazado por seguridad: no se permiten declaraciones DOCTYPE ni ENTITY.'
            ]);
        }

        $errores = [];

        //  Validacion XML + XSD (LIBXML_NONET bloquea acceso a red externa)
        $previoErrores = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;

        $cargado = $dom->loadXML($contenidoXml, LIBXML_NONET | LIBXML_NOCDATA);
        $validoXsd = $cargado ? $dom->schemaValidate($this->rutaXsd) : false;

        if (!$cargado || !$validoXsd) {
            foreach (libxml_get_errors() as $error) {
                $errores[] = $this->formatearErrorLibxml($error);
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previoErrores);

            return $this->respuestaError($errores ?: ['El XML no cumple con el esquema XSD.']);
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previoErrores);

        $xml = simplexml_import_dom($dom);
        if (!$xml instanceof SimpleXMLElement) {
            return $this->respuestaError(['No fue posible interpretar el XML validado.']);
        }

        // 2. Verificación de seguridad: RIF del receptor debe coincidir con la empresa en .env
        $rifReceptorXml = strtoupper(trim((string) $xml->receptor->rif));
        if ($rifReceptorXml !== $this->rifEmpresaReceptora) {
            return $this->respuestaError([
                sprintf(
                    'RIF receptor no autorizado (%s); se esperaba %s.',
                    $rifReceptorXml,
                    $this->rifEmpresaReceptora
                ),
            ]);
        }

        // 3. Transformación XML -> Array estructurado
        $documento = $this->xmlAArray($xml);

        // 4. Validaciones de negocio, firma obligatoria y consistencia aritmética
        $erroresNegocio = $this->validarReglasNegocio($documento);
        if (!empty($erroresNegocio)) {
            return $this->respuestaError($erroresNegocio, $documento);
        }

        $jsonDocumento = json_encode(
            $documento,
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );

        // 5. Persistencia inmutable en MySQL (INSERT puro: rechaza duplicados)
        try {
            $this->guardarEnMySQL($documento, $jsonDocumento);
        } catch (PDOException $e) {
            $mensaje = $e->getMessage();
            if ((isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062) || str_contains($mensaje, 'Duplicate entry')) {
                $mensaje = str_contains($mensaje, 'hash_documento')
                    ? 'Documento duplicado: ya existe una factura registrada con este hashDocumento.'
                    : 'Factura duplicada: este proveedor ya registró este número de factura anteriormente.';
            } else {
                $mensaje = "Error al guardar en MySQL: {$mensaje}";
            }

            return [
                'ok' => false,
                'errores' => [$mensaje],
                'datos' => $documento,
                'json_formateado' => $jsonDocumento,
            ];
        }

        return [
            'ok' => true,
            'errores' => [],
            'datos' => $documento,
            'json_formateado' => $jsonDocumento,
        ];
    }

    

    
    private function xmlAArray(SimpleXMLElement $xml): array
    {
        $operaciones = [];
        foreach ($xml->operaciones->operacion as $op) {
            $descOp = isset($op->descripcion) ? trim((string) $op->descripcion) : '';
            $operaciones[] = [
                'codigo'         => trim((string) $op->codigo),
                'nombreProducto' => trim((string) $op->nombreProducto),
                'cantidad'       => (int) $op->cantidad,
                'descripcion'    => $descOp !== '' ? $descOp : null,
                'precioUnidad'   => round((float) $op->precioUnidad, 2),
                'totalLinea'     => round((float) $op->totalLinea, 2),
            ];
        }

        $descProveedor = isset($xml->proveedor->descripcion) ? trim((string) $xml->proveedor->descripcion) : '';
        $descuento = isset($xml->totales->descuento) ? round((float) $xml->totales->descuento, 2) : 0.0;

        return [
            'metadatos' => [
                'numeroDeFactura' => trim((string) $xml->metadatos->numeroDeFactura),
                'fechaDeEmision'  => trim((string) $xml->metadatos->fechaDeEmision),
                'moneda'          => strtoupper(trim((string) $xml->metadatos->moneda)),
            ],
            'proveedor' => [
                'nombre'      => trim((string) $xml->proveedor->nombre),
                'ubicacion'   => trim((string) $xml->proveedor->ubicacion),
                'rif'         => strtoupper(trim((string) $xml->proveedor->rif)),
                'descripcion' => $descProveedor !== '' ? $descProveedor : null,
            ],
            'receptor' => [
                'nombre'    => trim((string) $xml->receptor->nombre),
                'rif'       => strtoupper(trim((string) $xml->receptor->rif)),
                'ubicacion' => trim((string) $xml->receptor->ubicacion),
            ],
            'operaciones' => $operaciones,
            'totales' => [
                'subtotal'      => round((float) $xml->totales->subtotal, 2),
                'descuento'     => $descuento,
                'ivaPorcentaje' => round((float) $xml->totales->ivaPorcentaje, 2),
                'iva'           => round((float) $xml->totales->iva, 2),
                'total'         => round((float) $xml->totales->total, 2),
            ],
            'firmaElectronica' => [
                'algoritmo'     => trim((string) $xml->firmaElectronica->algoritmo),
                'hashDocumento' => strtolower(trim((string) $xml->firmaElectronica->hashDocumento)),
                'selloDigital'  => trim((string) $xml->firmaElectronica->selloDigital),
                'firmadoPor'    => trim((string) $xml->firmaElectronica->firmadoPor),
                'fechaFirma'    => trim((string) $xml->firmaElectronica->fechaFirma),
            ],
        ];
    }


    /**
     * Valida firma electronica obligatoria (SHA-256) y coherencia matematica de totales.

     */
    private function validarReglasNegocio(array $doc): array
    {
        $errores = [];

        // 1. Validar firma electronica y hash SHA-256 obligatorio
        $firma = $doc['firmaElectronica'];
        if (preg_match('/^[a-f0-9]{64}$/', $firma['hashDocumento']) !== 1) {
            $errores[] = 'Firma electrónica inválida: hashDocumento debe ser un hash SHA-256 de 64 caracteres hexadecimales.';
        }
    
        // 2. Validar consistencia aritmetica de lineas y totales
        $sumaLineas = 0.0;
        foreach ($doc['operaciones'] as $i => $op) {
            $esperadoLinea = round($op['cantidad'] * $op['precioUnidad'], 2);
            if (abs($esperadoLinea - $op['totalLinea']) > 0.01) {
                $errores[] = sprintf(
                    'Operación #%d (%s): totalLinea (%.2f) no coincide con cantidad * precioUnidad (%.2f).',
                    $i + 1,
                    $op['codigo'],
                    $op['totalLinea'],
                    $esperadoLinea
                );
            }
            $sumaLineas = round($sumaLineas + $op['totalLinea'], 2);
        }

        $totales = $doc['totales'];
        if (abs($sumaLineas - $totales['subtotal']) > 0.01) {
            $errores[] = sprintf('El subtotal (%.2f) no coincide con la suma de operaciones (%.2f).', $totales['subtotal'], $sumaLineas);
        }

        $baseImponible = round($totales['subtotal'] - $totales['descuento'], 2);
        $ivaEsperado = round($baseImponible * ($totales['ivaPorcentaje'] / 100), 2);
        if (abs($ivaEsperado - $totales['iva']) > 0.02) {
            $errores[] = sprintf('El IVA (%.2f) no coincide con %.2f%% sobre %.2f (esperado %.2f).', $totales['iva'], $totales['ivaPorcentaje'], $baseImponible, $ivaEsperado);
        }

        $totalEsperado = round($baseImponible + $totales['iva'], 2);
        if (abs($totalEsperado - $totales['total']) > 0.02) {
            $errores[] = sprintf('El total general (%.2f) no coincide con subtotal - descuento + iva (esperado %.2f).', $totales['total'], $totalEsperado);
        }

        return $errores;
    }

   
    private function guardarEnMySQL(array $doc, string $jsonDocumento): void
    {
       
        $sql = 'INSERT INTO facturas_recibidas (
                    numero_factura,
                    rif_proveedor,
                    fecha_emision,
                    moneda,
                    subtotal,
                    iva,
                    total_general,
                    hash_documento,
                    documento_json
                ) VALUES (
                    :numero_factura,
                    :rif_proveedor,
                    :fecha_emision,
                    :moneda,
                    :subtotal,
                    :iva,
                    :total_general,
                    :hash_documento,
                    :documento_json
                )';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':numero_factura' => $doc['metadatos']['numeroDeFactura'],
            ':rif_proveedor'  => $doc['proveedor']['rif'],
            ':fecha_emision'  => $doc['metadatos']['fechaDeEmision'],
            ':moneda'         => $doc['metadatos']['moneda'],
            ':subtotal'       => $doc['totales']['subtotal'],
            ':iva'            => $doc['totales']['iva'],
            ':total_general'  => $doc['totales']['total'],
            ':hash_documento' => $doc['firmaElectronica']['hashDocumento'],
            ':documento_json' => $jsonDocumento,
        ]);
    }

    
    private function respuestaError(array $errores, ?array $datos = null): array
    {
        return [
            'ok' => false,
            'errores' => $errores,
            'datos' => $datos,
            'json_formateado' => null,
        ];
    }

    private function formatearErrorLibxml(LibXMLError $error): string
    {
        return sprintf('[Linea %d] %s', $error->line, trim($error->message));
    }

    // =========================================================================
    // CONSULTAS PARA REVISIÓN ADMINISTRATIVA / CONTABLE Y EXPORTACIÓN JSON
    // =========================================================================

    
    public function listarFacturas(int $limite = 20): array
    {
        $sql = "SELECT
                    numero_factura,
                    rif_proveedor,
                    fecha_emision,
                    moneda,
                    subtotal,
                    iva,
                    total_general,
                    hash_documento,
                    fecha_registro,
                    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
                    JSON_LENGTH(documento_json, '$.operaciones') AS cantidad_operaciones,
                    CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.totales.descuento')), '0') AS DECIMAL(12,2)) AS descuento
                FROM facturas_recibidas
                ORDER BY fecha_registro DESC
                LIMIT :limite";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limite', max(1, $limite), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     *  Busca facturas que contengan un código dentro de `operaciones` (JSON).
     
     */
    public function buscarPorCodigoOperacion(string $codigoProducto): array
    {
        $sql = "SELECT
                    numero_factura,
                    rif_proveedor,
                    fecha_emision,
                    moneda,
                    total_general,
                    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre
                FROM facturas_recibidas
                WHERE JSON_CONTAINS(
                JSON_EXTRACT(documento_json, '$.operaciones'),
                    JSON_OBJECT('codigo', :codigo)
                )
                ORDER BY fecha_emision DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':codigo' => trim($codigoProducto)]);

        return $stmt->fetchAll();
    }

    /**
     * Consulta 3: Consulta facturas por RIF del proveedor para revision de un emisor.
     */
    public function buscarPorProveedor(string $rifProveedor): array
    {
        $sql = "SELECT
                    numero_factura,
                    fecha_emision,
                    moneda,
                    subtotal,
                    iva,
                    total_general,
                    hash_documento,
                    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre
                FROM facturas_recibidas
                WHERE rif_proveedor = :rif
                ORDER BY fecha_emision DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':rif' => strtoupper(trim($rifProveedor))]);

        return $stmt->fetchAll();
    }

    /**
     * Exporta el JSON almacenado de una factura y opcionalmente lo guarda en `output/`.
     */
    public function exportarJsonFactura(string $numeroFactura, string $rifProveedor, ?string $carpetaOutput = null): ?string
    {
        $sql = 'SELECT documento_json
                FROM facturas_recibidas
                WHERE numero_factura = :num AND rif_proveedor = :rif
                LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':num' => trim($numeroFactura),
            ':rif' => strtoupper(trim($rifProveedor)),
        ]);

        $fila = $stmt->fetch();
        if (!$fila || !isset($fila['documento_json'])) {
            return null;
        }

        $decoded = json_decode((string) $fila['documento_json'], true, 512, JSON_THROW_ON_ERROR);
        $jsonBonito = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        if ($carpetaOutput !== null && is_dir($carpetaOutput)) {
            $nombreArchivo = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$numeroFactura}_{$rifProveedor}") . '.json';
            file_put_contents(rtrim($carpetaOutput, '/\\') . DIRECTORY_SEPARATOR . $nombreArchivo, $jsonBonito);
        }

        return $jsonBonito;
    }
}