<?php
declare(strict_types=1);

function cargarEnv(string $rutaEnv): void
{
    if (!is_file($rutaEnv) || !is_readable($rutaEnv)) {
        throw new RuntimeException("No se encontró el archivo .env en: {$rutaEnv}");
    }

    $lineas = file($rutaEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lineas === false) {
        throw new RuntimeException("No se pudo leer el archivo .env en: {$rutaEnv}");
    }

    foreach ($lineas as $linea) {
        $linea = trim($linea);
        if ($linea === '' || str_starts_with($linea, '#') || !str_contains($linea, '=')) {
            continue;
        }

        [$clave, $valor] = explode('=', $linea, 2);
        $clave = trim($clave);
        $valor = trim($valor);

        if ($clave === '') {
            continue;
        }

        if (
            strlen($valor) >= 2 && (
                (str_starts_with($valor, '"') && str_ends_with($valor, '"')) ||
                (str_starts_with($valor, "'") && str_ends_with($valor, "'"))
            )
        ) {
            $valor = substr($valor, 1, -1);
        }

        $_ENV[$clave] = $valor;
        putenv("{$clave}={$valor}");
    }
}