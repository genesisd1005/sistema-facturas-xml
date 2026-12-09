USE facturacion_electronica;

-- Consulta 1: Listado de facturas con estado de firma extraído del campo JSON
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
    datos_adicionales->>'$.firma_electronica.algoritmo' AS algoritmo_firma
FROM facturas
ORDER BY id DESC;

-- Consulta 2 (Relacional JOIN): Detalle completo de operaciones de una factura específica
SELECT
    f.numero_factura,
    f.fecha_emision,
    f.moneda,
    d.codigo_producto,
    d.nombre_producto,
    d.descripcion,
    d.cantidad,
    d.precio_unitario,
    d.total_linea,
    d.atributos_extra
FROM facturas f
INNER JOIN factura_detalles d ON d.factura_id = f.id
WHERE f.numero_factura = 'FAC-2026-0001'
ORDER BY d.id ASC;

-- Consulta 3 (Agregación): Totales facturados agrupados por proveedor y moneda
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
ORDER BY total_facturado DESC;

-- Consulta 4 (Semiestructurada JSON): Filtrar facturas firmadas electrónicamente o que contengan un código de producto dentro del JSON
SELECT
    id,
    numero_factura,
    fecha_emision,
    moneda,
    proveedor_nombre,
    total,
    datos_adicionales->>'$.firma_electronica.firmado_por' AS firmado_por,
    datos_adicionales->>'$.firma_electronica.fecha_firma' AS fecha_firma,
    JSON_EXTRACT(datos_adicionales, '$.codigos_productos') AS codigos_productos
FROM facturas
WHERE JSON_EXTRACT(datos_adicionales, '$.tiene_firma') = true
   OR JSON_CONTAINS(datos_adicionales, JSON_QUOTE('ELEC-101'), '$.codigos_productos');
