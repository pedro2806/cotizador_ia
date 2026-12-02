<?php
/**
 * Diagnóstico: qué candidatos devuelve la búsqueda para una línea y en
 * qué orden quedan tras el filtro + la regla fija del objeto.
 *
 * Uso: correrlo en CLI, en la máquina donde corre la app (local o servidor):
 *   php diag_candidatos.php "calibración de cmm"
 * Herramienta de diagnóstico en el repo, no está conectada a la app;
 * se puede borrar cuando ya no haga falta.
 * Tarda lo mismo que una subida real (el filtro llama a Ollama).
 */
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/funcionesWorker.php';

$busqueda = $argv[1] ?? 'calibración de cmm';
$accion = 'calibracion';

echo "Búsqueda: $busqueda\n";
echo "¿Existe filtrarObjetosBusqueda? " . (function_exists('filtrarObjetosBusqueda') ? 'SÍ' : 'NO') . "\n";
echo "¿Existe ordenarPorObjetoBuscado? " . (function_exists('ordenarPorObjetoBuscado') ? 'SÍ' : 'NO') . "\n";
$objetos = function_exists('filtrarObjetosBusqueda') ? filtrarObjetosBusqueda($busqueda, $accion) : [];
echo "Objetos: [" . implode(', ', $objetos) . "]\n";

$GLOBALS['filtro_ollama_aplicado'] = false;
$res = obtenerOpcionesUnicasHistoricas($busqueda, 'todas', null, $conn);
echo "¿El filtro llamó a Ollama? " . (!empty($GLOBALS['filtro_ollama_aplicado']) ? 'SÍ' : 'NO') . "\n";

if ($res === 'noValido') {
    echo "Resultado: noValido\n";
    exit(0);
}
if (!is_array($res) || empty($res)) {
    echo "Resultado: sin candidatos\n";
    exit(0);
}
echo "Candidatos finales (" . count($res) . "):\n";
foreach ($res as $i => $fila) {
    $desc = (string) ($fila['descripcion'] ?? '');
    $marca = '';
    foreach ($objetos as $t) {
        if ($t !== '' && stripos($desc, $t) !== false) { $marca = ' [TRAE OBJETO]'; break; }
    }
    echo "  " . ($i + 1) . ". " . ($fila['CDMESS'] ?? '?') . " — " . substr($desc, 0, 70) . $marca . "\n";
}
echo "Primero: " . ($res[0]['CDMESS'] ?? '?') . "\n";
