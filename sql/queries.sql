-- ============================================================================
-- Consultas SQL de demostracion (Relacionales, Agregadas y JSON)
-- Base de datos: facturacion_electronica
-- Tabla: facturas_recibidas
-- Compatible con MySQL 5.7+ (sin usar el operador ->> ni JSON_TABLE)
-- ============================================================================

USE facturacion_electronica;

-- ----------------------------------------------------------------------------
-- 1. CONSULTAS RELACIONALES + EXTRACCIoN JSON
-- ----------------------------------------------------------------------------

-- 1.1 Listado general de facturas recibidas con datos del proveedor, ítems y descuento
SELECT
    numero_factura,
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
    fecha_emision,
    moneda,
    JSON_LENGTH(documento_json, '$.operaciones') AS cantidad_operaciones,
    subtotal,
    CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.totales.descuento')), '0') AS DECIMAL(12,2)) AS descuento,
    iva,
    total_general,
    hash_documento,
    fecha_registro
FROM facturas_recibidas
ORDER BY fecha_registro DESC
LIMIT 20;

-- 1.2 Auditoria de facturas recibidas por RIF de proveedor
SELECT
    numero_factura,
    fecha_emision,
    moneda,
    subtotal,
    iva,
    total_general,
    hash_documento,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre
FROM facturas_recibidas
WHERE rif_proveedor = 'J-30888777-2'
ORDER BY fecha_emision DESC;

-- 1.3 Filtro por moneda y rango de fechas de emisión
SELECT
    numero_factura,
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
    fecha_emision,
    moneda,
    total_general
FROM facturas_recibidas
WHERE moneda = 'USD'
  AND fecha_emision BETWEEN '2026-01-01' AND '2026-12-31'
ORDER BY fecha_emision DESC, total_general DESC;

-- ----------------------------------------------------------------------------
-- 2. CONSULTAS AGREGADAS Y CONSOLIDADOS
-- ----------------------------------------------------------------------------

-- 2.1 Consolidado por proveedor y moneda (cantidad de facturas y sumatorias)
SELECT
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
    moneda,
    COUNT(*) AS total_facturas,
    SUM(subtotal) AS suma_subtotal,
    SUM(CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.totales.descuento')), '0') AS DECIMAL(12,2))) AS suma_descuentos,
    SUM(iva) AS suma_iva,
    SUM(total_general) AS total_facturado
FROM facturas_recibidas
GROUP BY
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')),
    moneda
ORDER BY total_facturado DESC;

-- 2.2 Totales generales agrupados por moneda
SELECT
    moneda,
    COUNT(*) AS cantidad_facturas,
    SUM(subtotal) AS total_subtotal,
    SUM(iva) AS total_iva,
    SUM(total_general) AS total_general
FROM facturas_recibidas
GROUP BY moneda
ORDER BY moneda ASC;

-- ----------------------------------------------------------------------------
-- 3. CONSULTAS SEMIESTRUCTURADAS SOBRE documento_json
-- ----------------------------------------------------------------------------

-- 3.1 Buscar facturas que contengan un código específico en operaciones[]
SELECT
    numero_factura,
    rif_proveedor,
    fecha_emision,
    moneda,
    total_general,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre
FROM facturas_recibidas
WHERE JSON_CONTAINS(
    JSON_EXTRACT(documento_json, '$.operaciones'),
    JSON_OBJECT('codigo', 'NET-301')
)
ORDER BY fecha_emision DESC;

-- 3.2 Listar únicamente las facturas que aplicaron descuento (> 0)
SELECT
    numero_factura,
    rif_proveedor,
    moneda,
    subtotal,
    CAST(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.totales.descuento')) AS DECIMAL(12,2)) AS descuento,
    total_general
FROM facturas_recibidas
WHERE CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.totales.descuento')), '0') AS DECIMAL(12,2)) > 0
ORDER BY descuento DESC;

-- 3.3 Buscar por algoritmo de firma o texto parcial en la descripción del proveedor
SELECT
    numero_factura,
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.descripcion')) AS proveedor_descripcion,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.firmaElectronica.algoritmo')) AS algoritmo_firma,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.firmaElectronica.firmadoPor')) AS firmado_por
FROM facturas_recibidas
WHERE JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.firmaElectronica.algoritmo')) = 'SHA-256'
  AND LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.descripcion')), '')) LIKE '%cloud%';

-- 3.4 Detectar facturas donde la descripción opcional del proveedor es NULL
SELECT
    numero_factura,
    rif_proveedor,
    JSON_UNQUOTE(JSON_EXTRACT(documento_json, '$.proveedor.nombre')) AS proveedor_nombre,
    total_general
FROM facturas_recibidas
WHERE JSON_TYPE(JSON_EXTRACT(documento_json, '$.proveedor.descripcion')) = 'NULL';