CREATE DATABASE IF NOT EXISTS facturacion_electronica
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE facturacion_electronica;

CREATE TABLE IF NOT EXISTS facturas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    numero_factura VARCHAR(50) NOT NULL UNIQUE,
    fecha_emision DATE NOT NULL,
    moneda VARCHAR(10) NOT NULL DEFAULT 'USD',
    proveedor_rif VARCHAR(20) NOT NULL,
    proveedor_nombre VARCHAR(150) NOT NULL,
    proveedor_ubicacion VARCHAR(200) NOT NULL,
    receptor_rif VARCHAR(20) NOT NULL,
    receptor_nombre VARCHAR(150) NOT NULL,
    receptor_ubicacion VARCHAR(200) NOT NULL,
    subtotal DECIMAL(12, 2) NOT NULL,
    descuento DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    iva_porcentaje DECIMAL(5, 2) NOT NULL DEFAULT 16.00,
    impuesto DECIMAL(12, 2) NOT NULL,
    total DECIMAL(12, 2) NOT NULL,
    datos_adicionales JSON NULL,
    fecha_registro TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_facturas_fecha (fecha_emision),
    INDEX idx_facturas_proveedor_rif (proveedor_rif),
    INDEX idx_facturas_moneda (moneda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS factura_detalles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    factura_id INT NOT NULL,
    codigo_producto VARCHAR(50) NOT NULL,
    nombre_producto VARCHAR(150) NOT NULL,
    descripcion VARCHAR(255) NOT NULL,
    cantidad INT NOT NULL,
    precio_unitario DECIMAL(12, 2) NOT NULL,
    total_linea DECIMAL(12, 2) NOT NULL,
    atributos_extra JSON NULL,
    INDEX idx_detalles_codigo (codigo_producto),
    FOREIGN KEY (factura_id) REFERENCES facturas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
