<?php
/**
 * ========================================================================
 * ACTUALIZAR TARIFARIO VALIDADO — refresco manual desde el tarifario
 * ========================================================================
 * El tarifario se actualiza cada tanto (semana, mes, cada tercer día) y
 * tarifario_validado es solo una tabla de consulta con los precios ya
 * validados, normalizados a USD. Este script la refresca a mano, en dos
 * pasos:
 *
 *   1. GET: muestra un formulario con los dos tipos de cambio del día
 *      (pesos por 1 dólar y dólares por 1 euro). Los campos se
 *      pre-llenan con los últimos tipos usados, guardados en la
 *      tablita config_tipos_cambio (el script la crea sola si no
 *      existe). Los tipos NO viven en core/config.php: se teclean en
 *      cada refresco con el valor del día.
 *   2. POST: valida que los dos tipos sean numéricos y > 0, corre la
 *      sincronización y muestra el reporte.
 *
 * La sincronización solo busca y reemplaza si hay cambios: para cada
 * código ACTIVE del tarifario solo INSERTA si no existe en
 * tarifario_validado, y solo ACTUALIZA si el precio en USD, el precio
 * en MXN o la divisa realmente cambiaron; si todo es igual la fila no
 * se reescribe y cuenta como "sin cambio". Además desactiva
 * (activo = 0, sin borrar) los códigos que ya no están ACTIVE en el
 * tarifario, y NO reactiva nada: un código des-validado a mano
 * (activo = 0) sigue en 0 aunque siga ACTIVE en el tarifario.
 *
 * ÁREAS: en tarifario_validado va ÚNICAMENTE lo de las áreas
 * validadas, que viven en la tabla areas_validadas (una fila por
 * área; el script la crea sola si no existe y la siembra con las 15
 * áreas iniciales si está vacía). El formulario trae un textarea con
 * las áreas actuales, una por línea: Pedro agrega o quita áreas ahí
 * y el refresco actualiza tarifario_validado en base a esa lista.
 * Las filas con otro AREA —por ejemplo los productos con
 * 'Ventas Galdabini' o 'Ventas Scantech'— o con AREA NULL/vacío
 * quedan fuera: se reportan como omitidas y, si ya estaban en la
 * tabla, se desactivan por área (sin borrar).
 *
 * Se asume que tarifario_validado ya existe con su carga inicial (el
 * script NO verifica su existencia).
 *
 * Uso: abrir esta página con sesión activa (misma protección que el
 * monitor y el cargador). Volver a correrlo sin cambios no reescribe
 * nada (idempotente).
 *
 * SUBIDA DEL TARIFARIO POR CSV (2026-12-03): segunda sección de esta
 * misma página, con un input file y el botón "Actualizar tarifario".
 * Reemplaza el tarifario completo desde un CSV con todos los códigos:
 * la carga va a una tabla de staging (tarifario_carga) y se intercambia
 * con la viva en un RENAME atómico; la tabla anterior queda guardada
 * como tarifario_respaldo. La subida adapta la tabla (agrega CDFAM,
 * CDTIPO, CDAREA, IDSCOT y MODELO; ensancha PRECIO, SUBAREA, AREA,
 * MARCA y DESCRIPCION) y no calcula DETALLE (ningún código la lee;
 * queda en NULL).
 * ========================================================================
 */

/** Áreas validadas iniciales (siembra de areas_validadas cuando está vacía). */
function areasValidadasPorDefecto()
{
    return [
        'Servicios Electrica',
        'Laboratorio Electrica',
        'Servicios Temperatura',
        'Laboratorio Temperatura',
        'Laboratorio Calibraciones',
        'Servicios Fuerza',
        'Servicios Presion',
        'Laboratorio Fuerza',
        'Servicios Calibraciones',
        'Laboratorio Presion',
        'Servicios Par Torsional',
        'Laboratorio Par Torsional',
        'Laboratorio Volumen',
        'Laboratorio ensayos fuerza',
        'Laboratorio Tiempo y Frecuencia',
    ];
}

/** Crea la tabla de áreas validadas, si no existe. */
function crearTablaAreasValidadas($conn)
{
    $conn->query(
        'CREATE TABLE IF NOT EXISTS areas_validadas (' .
        'area VARCHAR(100) NOT NULL, ' .
        'PRIMARY KEY (area)' .
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

/** Siembra las 15 áreas iniciales cuando la tabla está vacía. */
function sembrarAreasValidadas($conn)
{
    $stmt = $conn->prepare('INSERT IGNORE INTO areas_validadas (area) VALUES (?)');
    foreach (areasValidadasPorDefecto() as $area) {
        $stmt->bind_param('s', $area);
        $stmt->execute();
    }
    $stmt->close();
}

/** Áreas validadas actuales, ordenadas. */
function obtenerAreasValidadas($conn)
{
    $stmt = $conn->prepare('SELECT area FROM areas_validadas ORDER BY area');
    $stmt->execute();
    $res = $stmt->get_result();
    $areas = [];
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $fila) {
        $areas[] = (string) $fila['area'];
    }
    $stmt->close();
    return $areas;
}

/**
 * Reemplazo completo de la lista de áreas validadas (DELETE + INSERT).
 * Se llama dentro de la transacción del refresco, así que si el
 * refresco falla, el cambio de lista también se revierte.
 */
function guardarAreasValidadas($conn, array $areas)
{
    $stmt = $conn->prepare('DELETE FROM areas_validadas');
    $stmt->execute();
    $stmt->close();
    $stmt = $conn->prepare('INSERT INTO areas_validadas (area) VALUES (?)');
    foreach ($areas as $area) {
        $stmt->bind_param('s', $area);
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Lee el textarea de áreas línea por línea: TRIM, se descartan las
 * vacías y se eliminan duplicados (se conserva el orden). Devuelve
 * la lista (posiblemente vacía: el llamador debe rechazarla).
 */
function normalizarAreasTextarea($raw)
{
    $areas = [];
    $vistos = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) ($raw ?? '')) as $linea) {
        $area = trim($linea);
        if ($area === '' || isset($vistos[$area])) {
            continue;
        }
        $vistos[$area] = true;
        $areas[] = $area;
    }
    return $areas;
}

/**
 * Lista de áreas como valores entre comillas para un IN de SQL (los
 * valores vienen de la tabla areas_validadas, no del usuario directo;
 * se escapan las comillas simples por seguridad).
 */
function areasInSql(array $areas)
{
    $partes = array_map(
        static fn($a) => "'" . str_replace("'", "''", $a) . "'",
        $areas
    );
    return implode(', ', $partes);
}

/**
 * Refresca tarifario_validado desde el tarifario, en una transacción.
 *
 * Solo escribe cuando hay cambio real: inserta los códigos nuevos y
 * actualiza los que cambiaron de precio o divisa; las filas idénticas
 * no se reescriben y cuentan como "sin cambio". Solo entran los
 * códigos cuya AREA está en la lista de áreas validadas.
 *
 * @param object $conn        Conexión mysqli (o compatible en pruebas).
 * @param float  $tipoMxnUsd Pesos por 1 dólar.
 * @param float  $tipoEurUsd Dólares por 1 euro.
 * @param array|null $areas   Lista de áreas validadas a usar. Si se
 *               pasa, primero se guarda (reemplazo completo) en
 *               areas_validadas dentro de la misma transacción. Si es
 *               null, se lee la lista actual de areas_validadas.
 * @return array Reporte: nuevos, actualizados, sin_cambio, desactivados,
 *               desactivados_por_area, omitidos (lista de
 *               ['cdmess','motivo']), total, areas (lista usada),
 *               tipo_mxn_usd, tipo_eur_usd.
 * @throws InvalidArgumentException si algún tipo de cambio falta o <= 0,
 *               o si la lista de áreas queda vacía.
 * @throws Throwable si falla la BD (la transacción se revierte).
 */
function refrescarTarifarioValidado($conn, $tipoMxnUsd, $tipoEurUsd, $areas = null)
{
    if (!is_numeric($tipoMxnUsd) || (float) $tipoMxnUsd <= 0) {
        throw new InvalidArgumentException(
            'El tipo de cambio MXN/USD falta o no es válido (debe ser un número mayor que 0).'
        );
    }
    if (!is_numeric($tipoEurUsd) || (float) $tipoEurUsd <= 0) {
        throw new InvalidArgumentException(
            'El tipo de cambio EUR/USD falta o no es válido (debe ser un número mayor que 0).'
        );
    }
    $tipoMxnUsd = (float) $tipoMxnUsd;
    $tipoEurUsd = (float) $tipoEurUsd;
    if ($areas !== null) {
        $areas = normalizarAreasTextarea(implode("\n", $areas));
        if ($areas === []) {
            throw new InvalidArgumentException(
                'No hay áreas validadas: agrega al menos un área en el formulario.'
            );
        }
    }

    $reporte = [
        'nuevos' => 0,
        'actualizados' => 0,
        'sin_cambio' => 0,
        'desactivados' => 0,
        'desactivados_por_area' => 0,
        'omitidos' => [],
        'total' => 0,
        'areas' => [],
        'tipo_mxn_usd' => $tipoMxnUsd,
        'tipo_eur_usd' => $tipoEurUsd,
    ];

    $conn->begin_transaction();
    try {
        // 0. Lista de áreas: si viene del formulario se guarda primero
        //    (reemplazo completo, en la misma transacción: si el
        //    refresco falla, el cambio de lista también se revierte).
        //    Si no viene, se lee la actual de la tabla.
        if ($areas !== null) {
            guardarAreasValidadas($conn, $areas);
        } else {
            $areas = obtenerAreasValidadas($conn);
            if ($areas === []) {
                throw new InvalidArgumentException(
                    'No hay áreas validadas configuradas en areas_validadas.'
                );
            }
        }
        $reporte['areas'] = $areas;
        // 1. Candidatos ACTIVE del tarifario (se clasifica en PHP para
        //    poder listar los omitidos con su motivo).
        $stmt = $conn->prepare(
            "SELECT TRIM(CDMESS) AS cdmess, PRECIO, Divisa, AREA FROM tarifario WHERE STATUS = 'ACTIVE'"
        );
        $stmt->execute();
        $res = $stmt->get_result();
        $candidatos = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();

        // 2. Estado actual de tarifario_validado (para clasificar cada
        //    fila como nueva, actualizada o sin cambio).
        $stmt = $conn->prepare(
            'SELECT cdmess, precio_validado_usd, precio_validado_mxn, divisa_original, activo FROM tarifario_validado'
        );
        $stmt->execute();
        $res = $stmt->get_result();
        $actuales = [];
        foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $fila) {
            $actuales[$fila['cdmess']] = $fila;
        }
        $stmt->close();

        // 3. Upsert solo cuando hay cambio real. El ON DUPLICATE KEY
        //    UPDATE solo toca las columnas de precio y divisa: NUNCA
        //    toca `activo`, para que una des-validación manual
        //    (activo = 0) se respete. Las filas idénticas no se
        //    ejecutan: no se reescriben.
        $upsert = $conn->prepare(
            'INSERT INTO tarifario_validado (cdmess, precio_validado_usd, precio_validado_mxn, divisa_original, activo) ' .
            'VALUES (?, ?, ?, ?, 1) ' .
            'ON DUPLICATE KEY UPDATE precio_validado_usd = VALUES(precio_validado_usd), ' .
            'precio_validado_mxn = VALUES(precio_validado_mxn), ' .
            'divisa_original = VALUES(divisa_original)'
        );
        foreach ($candidatos as $c) {
            $codigo = trim((string) ($c['cdmess'] ?? ''));
            $precio = $c['PRECIO'] ?? null;
            $divisa = strtoupper(trim((string) ($c['Divisa'] ?? '')));
            if ($codigo === '') {
                continue; // Sin clave: no hay nada que sincronizar.
            }
            // Área: solo las de la lista de áreas validadas. Otro
            // AREA (p. ej. los productos 'Ventas Galdabini' /
            // 'Ventas Scantech') o sin área queda fuera y se reporta
            // como omitido.
            $area = trim((string) ($c['AREA'] ?? ''));
            if (!in_array($area, $areas, true)) {
                $reporte['omitidos'][] = [
                    'cdmess' => $codigo,
                    'motivo' => 'área no validada (' . ($area === '' ? 'sin área' : $area) . ')',
                ];
                continue;
            }
            if (!is_numeric($precio) || (float) $precio <= 0) {
                $reporte['omitidos'][] = ['cdmess' => $codigo, 'motivo' => 'precio inválido o en cero'];
                continue;
            }
            if (!in_array($divisa, ['USD', 'MXN', 'EUR'], true)) {
                $reporte['omitidos'][] = ['cdmess' => $codigo, 'motivo' => 'divisa no soportada (' . $divisa . ')'];
                continue;
            }
            $precio = (float) $precio;
            if ($divisa === 'USD') {
                $usd = round($precio, 2);
                $mxn = null;
            } elseif ($divisa === 'MXN') {
                $usd = round($precio / $tipoMxnUsd, 2);
                $mxn = round($precio, 2);
            } else { // EUR
                $usd = round($precio * $tipoEurUsd, 2);
                $mxn = null;
            }

            if (!isset($actuales[$codigo])) {
                $reporte['nuevos']++;
                $escribir = true;
            } elseif (tarifarioPrecioIgual($actuales[$codigo], $usd, $mxn, $divisa)) {
                $reporte['sin_cambio']++;
                $escribir = false; // Idéntica: no se reescribe.
            } else {
                $reporte['actualizados']++;
                $escribir = true;
            }

            if ($escribir) {
                // bind_param exige referencias: se pasan variables, no
                // expresiones (en PHP 8 un cast directo truena).
                $upsert->bind_param('sdss', $codigo, $usd, $mxn, $divisa);
                $upsert->execute();
            }
        }
        $upsert->close();

        // 4. Desactivar (sin borrar) los códigos que ya no están ACTIVE
        //    en el tarifario. Solo toca los que hoy están en 1: nada se
        //    reactiva. El subquery excluye CDMESS nulos o vacíos para que
        //    un NULL no bloquee el NOT IN.
        $desactivar = $conn->prepare(
            'UPDATE tarifario_validado SET activo = 0 ' .
            "WHERE activo = 1 AND cdmess NOT IN (SELECT TRIM(CDMESS) FROM tarifario WHERE STATUS = 'ACTIVE' AND CDMESS IS NOT NULL AND TRIM(CDMESS) != '')"
        );
        $desactivar->execute();
        $reporte['desactivados'] = (int) $desactivar->affected_rows;
        $desactivar->close();

        // 4b. Desactivar por área (sin borrar): códigos que sí están
        // ACTIVE en el tarifario pero con un AREA fuera de la lista
        // de áreas validadas (o sin área). Se cuentan aparte. Son un
        // conjunto disjunto del paso anterior (esos no están ACTIVE).
        // La subquery es correlacionada con EXISTS, no un FROM sobre
        // la tabla destino, así que MySQL la acepta.
        $desactivarArea = $conn->prepare(
            'UPDATE tarifario_validado SET activo = 0 ' .
            'WHERE activo = 1 AND EXISTS (SELECT 1 FROM tarifario t ' .
            'WHERE TRIM(t.CDMESS) = tarifario_validado.cdmess AND t.STATUS = \'ACTIVE\' ' .
            "AND (t.AREA IS NULL OR TRIM(t.AREA) = '' OR TRIM(t.AREA) NOT IN (" . areasInSql($areas) . ')))'
        );
        $desactivarArea->execute();
        $reporte['desactivados_por_area'] = (int) $desactivarArea->affected_rows;
        $desactivarArea->close();

        // 5. Total en la tabla tras el refresco.
        $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM tarifario_validado');
        $stmt->execute();
        $res = $stmt->get_result();
        $fila = $res ? $res->fetch_assoc() : null;
        $reporte['total'] = (int) ($fila['total'] ?? 0);
        $stmt->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return $reporte;
}

/**
 * Compara una fila existente con los valores calculados, con 2 decimales.
 * NULL se compara con NULL (el precio en MXN solo se guarda para MXN).
 */
function tarifarioPrecioIgual($fila, $usd, $mxn, $divisa)
{
    $fmt = static function ($v) {
        return $v === null ? null : number_format((float) $v, 2, '.', '');
    };
    return $fmt($fila['precio_validado_usd']) === $fmt($usd)
        && $fmt($fila['precio_validado_mxn']) === $fmt($mxn)
        && strtoupper(trim((string) $fila['divisa_original'])) === $divisa;
}

/** Crea la tablita de últimos tipos de cambio usados, si no existe. */
function crearTablaConfigTiposCambio($conn)
{
    $conn->query(
        'CREATE TABLE IF NOT EXISTS config_tipos_cambio (' .
        'clave VARCHAR(50) NOT NULL, ' .
        'valor DECIMAL(12,4) NOT NULL, ' .
        'fecha_actualizacion TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ' .
        'PRIMARY KEY (clave)' .
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

/**
 * Últimos tipos de cambio usados (para pre-llenar el formulario).
 * Devuelve ['MXN_USD' => float|null, 'EUR_USD' => float|null].
 */
function obtenerTiposCambioGuardados($conn)
{
    $stmt = $conn->prepare(
        "SELECT clave, valor FROM config_tipos_cambio WHERE clave IN ('MXN_USD', 'EUR_USD')"
    );
    $stmt->execute();
    $res = $stmt->get_result();
    $guardados = ['MXN_USD' => null, 'EUR_USD' => null];
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $fila) {
        $guardados[$fila['clave']] = (float) $fila['valor'];
    }
    $stmt->close();
    return $guardados;
}

/** Guarda los tipos de cambio usados en un refresco exitoso. */
function guardarTiposCambio($conn, $tipoMxnUsd, $tipoEurUsd)
{
    $stmt = $conn->prepare(
        'INSERT INTO config_tipos_cambio (clave, valor) VALUES (?, ?) ' .
        'ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
    );
    $clave = 'MXN_USD';
    $valor = (float) $tipoMxnUsd;
    $stmt->bind_param('sd', $clave, $valor);
    $stmt->execute();
    $clave = 'EUR_USD';
    $valor = (float) $tipoEurUsd;
    $stmt->bind_param('sd', $clave, $valor);
    $stmt->execute();
    $stmt->close();
}

/**
 * Normaliza lo tecleado en el formulario a un tipo de cambio válido.
 * Acepta coma decimal ("17,20"). Devuelve float o null si no es un
 * número mayor que 0.
 */
function normalizarTipoCambio($raw)
{
    if ($raw === null) {
        return null;
    }
    $texto = trim((string) $raw);
    if ($texto === '') {
        return null;
    }
    $texto = str_replace(',', '.', $texto);
    if (!is_numeric($texto) || (float) $texto <= 0) {
        return null;
    }
    return (float) $texto;
}

/** Formatea un tipo guardado para mostrarlo en el campo del formulario. */
function formatoTipoCambio($valor)
{
    if ($valor === null || $valor === '') {
        return '';
    }
    return rtrim(rtrim(number_format((float) $valor, 4, '.', ''), '0'), '.');
}

// ========================================================================
// SUBIDA DEL TARIFARIO POR CSV (2026-12-03)
// ========================================================================
// Sección nueva en esta misma página (la opción de refresco de arriba
// no cambia): un formulario con un input file y el botón "Actualizar
// tarifario" que reemplaza el tarifario completo desde un CSV con todos
// los códigos (el DimTarifario). Al subirlo se borra todo y se vuelve
// a agregar: la carga va a una tabla de staging y, si todo sale bien,
// se intercambia con la viva en un RENAME atómico; la tabla anterior
// queda guardada como tarifario_respaldo. Si algo falla antes del
// intercambio, la tabla viva no se toca.
//
// La tabla tarifario es MyISAM (sin transacciones), así que el
// reemplazo NO se hace con DELETE + INSERT en transacción: un fallo a
// mitad dejaría la tabla medio vacía. El intercambio por RENAME es la
// forma segura en MyISAM.
//
// DETALLE: la columna existe en la tabla pero ningún código del repo
// la lee (verificado en todo master 2026-12-03); la subida no la
// calcula y queda en NULL. En las 2 filas de muestra del dump,
// DETALLE era el SUBAREA en mayúsculas, por si algún día se quiere
// reconstruir.
// ========================================================================

/**
 * Columnas del CSV y su correspondencia con la tabla tarifario.
 * La búsqueda es por nombre de encabezado (no por posición), así que
 * el orden de las columnas del archivo no importa. 'DESCRIPC' se
 * acepta como alias de 'DESCRIPCION' (así venía en una versión vieja
 * del listado).
 */
function columnasCSVTarifario()
{
    return [
        'CDMESS' => 'CDMESS',
        'P-S' => 'PS',
        'CDFAM' => 'CDFAM',
        'CDTIPO' => 'CDTIPO',
        'CDAREA' => 'CDAREA',
        'SUBAREA' => 'SUBAREA',
        'IDSCOT' => 'IDSCOT',
        'AREASCOT' => 'AREA',
        'MARCA' => 'MARCA',
        'PRECIO' => 'PRECIO',
        'DIVISA' => 'DIVISA',
        'STATUS' => 'STATUS',
        'DESCRIPCION' => 'DESCRIPCION',
        'DESCRIPC' => 'DESCRIPCION',
        'MODELO' => 'MODELO',
    ];
}

/**
 * Columnas que el CSV trae y la tabla aún no tiene (2026-12-03, sobre
 * la tabla actual: CDMESS, PS, SUBAREA, AREA, MARCA, PRECIO, DIVISA,
 * STATUS, DESCRIPCION, DETALLE). CDFAM, CDTIPO y CDAREA vienen vacías
 * en el archivo de ejemplo y también en el oficial, pero se crean
 * igual para los archivos que sí las traigan. Los largos salen del
 * archivo oficial (22,746 renglones): IDSCOT llega a 64 caracteres y
 * MODELO a 175, así que van con holgura (100 y 255).
 */
function columnasNuevasTarifario()
{
    return [
        'CDFAM' => 'CDFAM VARCHAR(20) NULL',
        'CDTIPO' => 'CDTIPO VARCHAR(20) NULL',
        'CDAREA' => 'CDAREA VARCHAR(20) NULL',
        'IDSCOT' => 'IDSCOT VARCHAR(100) NULL',
        'MODELO' => 'MODELO VARCHAR(255) NULL',
    ];
}

/**
 * Asegura que tarifario tenga las columnas del CSV (ALTER idempotente:
 * solo agrega las que faltan y solo ensancha las que les falta largo).
 * Los largos salen del archivo oficial (22,746 renglones, medido
 * 2026-12-03): PRECIO llega a 10 caracteres ('2420884.00'), SUBAREA
 * a 37, AREA (AREASCOT) a 35, MARCA a 23, DESCRIPCION a 2,114, IDSCOT
 * a 64 y MODELO a 175. El primer intento con el archivo oficial falló
 * con "Data too long for column 'MODELO'" porque MODELO era
 * VARCHAR(100); por eso los objetivos llevan holgura. El refresco lee
 * PRECIO como número (is_numeric + (float)), así que ensanchar el
 * varchar no le afecta. Devuelve la lista de cambios aplicados (vacía
 * si la tabla ya estaba completa).
 */
function asegurarColumnasTarifario($conn)
{
    $res = $conn->query('SHOW COLUMNS FROM tarifario');
    $columnas = [];
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $fila) {
        $columnas[strtoupper((string) ($fila['Field'] ?? ''))] = strtolower((string) ($fila['Type'] ?? ''));
    }
    $cambios = [];
    foreach (columnasNuevasTarifario() as $nombre => $definicion) {
        if (!isset($columnas[$nombre])) {
            $conn->query('ALTER TABLE tarifario ADD COLUMN ' . $definicion);
            $cambios[] = 'se agregó la columna ' . $nombre;
            // Anotar el tipo recién creado: el ensanche de abajo debe
            // verlo (el ADD deja IDSCOT en 100 y MODELO en 255, y el
            // objetivo es 200/8500; sin esto el ensanche los saltaba
            // porque no estaban en el mapa).
            if (preg_match('/\b(varchar\(\d+\))/i', $definicion, $m)) {
                $columnas[$nombre] = strtolower($m[1]);
            }
        }
    }
    // Ensanchar solo si el largo actual es menor que el objetivo.
    // Incluye las columnas nuevas (IDSCOT, MODELO): si la tabla ya las
    // tiene de un intento anterior con el largo corto, aquí se corrigen.
    $ensanchar = [
        'PRECIO' => 20, 'SUBAREA' => 100, 'AREA' => 100, 'MARCA' => 100,
        'DESCRIPCION' => 3500, 'IDSCOT' => 200, 'MODELO' => 8500,
    ];
    foreach ($ensanchar as $nombre => $largo) {
        $tipo = $columnas[$nombre] ?? '';
        if (preg_match('/^varchar\((\d+)\)$/', $tipo, $m) && (int) $m[1] < $largo) {
            $conn->query('ALTER TABLE tarifario MODIFY COLUMN ' . $nombre . ' VARCHAR(' . $largo . ') NULL');
            $cambios[] = 'se ensanchó ' . $nombre . ' a VARCHAR(' . $largo . ')';
        }
    }
    return $cambios;
}

/**
 * Parsea el CSV del tarifario y valida sus renglones. Función pura de
 * archivo (sin BD), para poder probarla en CLI.
 *
 * El archivo es UTF-8 con BOM, separado por comas y con campos entre
 * comillas (fgetcsv). Las columnas se buscan por encabezado, no por
 * posición. El encabezado debe traer CDMESS; las demás columnas que
 * falten quedan en NULL.
 *
 * Un renglón es válido si trae CDMESS no vacío, sin duplicar otro
 * renglón del mismo archivo, y PRECIO numérico (se acepta coma decimal
 * "17,20"). Un guion '-' o un precio negativo se pone en 0.00 y el
 * renglón sí se carga (el refresco del validado ya omite los precios
 * en cero); esos renglones se listan en 'precios_en_cero' con su valor
 * original. STATUS vacío se toma como 'ACTIVE'. Los renglones
 * inválidos se descartan y se listan en 'errores' con su número de
 * línea, sin abortar el resto del archivo.
 *
 * @return array ['filas' => [fila por columna de BD], 'errores' =>
 *               [['linea'=>, 'cdmess'=>, 'motivo'=>]], 'precios_en_cero' =>
 *               [['linea'=>, 'cdmess'=>, 'precio_original'=>]], 'leidas' => int]
 * @throws InvalidArgumentException si el archivo no se puede leer, no
 *               trae encabezado o no trae la columna CDMESS.
 */
function parsearCSVTarifario($ruta)
{
    $h = @fopen($ruta, 'r');
    if ($h === false) {
        throw new InvalidArgumentException('No se pudo leer el archivo CSV.');
    }
    try {
        $encabezado = fgetcsv($h, 0, ',', '"', '\\');
        if ($encabezado === false || $encabezado === [null]) {
            throw new InvalidArgumentException('El archivo está vacío o no trae encabezado.');
        }
        // BOM UTF-8 al inicio del primer encabezado.
        if (isset($encabezado[0]) && str_starts_with((string) $encabezado[0], "\xEF\xBB\xBF")) {
            $encabezado[0] = substr((string) $encabezado[0], 3);
        }
        $mapa = columnasCSVTarifario();
        $indices = [];
        foreach ($encabezado as $i => $celda) {
            $nombre = strtoupper(trim((string) $celda));
            if ($nombre === '' || !isset($mapa[$nombre])) {
                continue;
            }
            // Si el archivo trae DESCRIPCION y DESCRIPC, manda la primera.
            if (!isset($indices[$mapa[$nombre]])) {
                $indices[$mapa[$nombre]] = $i;
            }
        }
        if (!isset($indices['CDMESS'])) {
            throw new InvalidArgumentException('El CSV no trae la columna CDMESS.');
        }

        $filas = [];
        $errores = [];
        $preciosEnCero = [];
        $vistos = [];
        $leidas = 0;
        $linea = 1; // La 1 es el encabezado.
        while (($datos = fgetcsv($h, 0, ',', '"', '\\')) !== false) {
            $linea++;
            // Línea en blanco (solo el salto): se ignora sin contar.
            $todosVacios = true;
            foreach ($datos as $celda) {
                if (trim((string) $celda) !== '') {
                    $todosVacios = false;
                    break;
                }
            }
            if ($todosVacios) {
                continue;
            }
            $leidas++;
            $fila = [];
            foreach ($mapa as $columnaCsv => $columnaBd) {
                if ($columnaCsv === 'DESCRIPC') {
                    continue; // Alias: ya se resolvió en $indices.
                }
                $idx = $indices[$columnaBd] ?? null;
                $valor = ($idx !== null && isset($datos[$idx])) ? trim((string) $datos[$idx]) : '';
                $fila[$columnaBd] = ($valor === '') ? null : $valor;
            }
            $cdmess = trim((string) ($fila['CDMESS'] ?? ''));
            if ($cdmess === '') {
                $errores[] = ['linea' => $linea, 'cdmess' => '(sin código)', 'motivo' => 'CDMESS vacío'];
                continue;
            }
            if (isset($vistos[$cdmess])) {
                $errores[] = ['linea' => $linea, 'cdmess' => $cdmess, 'motivo' => 'código duplicado en el archivo'];
                continue;
            }
            $vistos[$cdmess] = true;
            $precio = (string) ($fila['PRECIO'] ?? '');
            // Coma decimal ("17,20") si no trae punto.
            if ($precio !== '' && strpos($precio, ',') !== false && strpos($precio, '.') === false) {
                $precio = str_replace(',', '.', $precio);
            }
            // Guion o precio negativo: se pone en 0 y el renglón sí se
            // carga (el refresco del validado ya omite los precios en
            // cero). Se lista aparte para que se vea qué códigos venían
            // sin precio.
            if ($precio === '-' || (is_numeric($precio) && (float) $precio < 0)) {
                $preciosEnCero[] = ['linea' => $linea, 'cdmess' => $cdmess, 'precio_original' => $precio];
                $precio = '0.00';
            } elseif ($precio === '' || !is_numeric($precio)) {
                $errores[] = ['linea' => $linea, 'cdmess' => $cdmess, 'motivo' => 'PRECIO inválido (' . ($precio === '' ? 'vacío' : $precio) . ')'];
                continue;
            }
            $fila['PRECIO'] = $precio;
            $fila['CDMESS'] = $cdmess;
            $status = trim((string) ($fila['STATUS'] ?? ''));
            $fila['STATUS'] = ($status === '') ? 'ACTIVE' : strtoupper($status);
            $divisa = trim((string) ($fila['DIVISA'] ?? ''));
            $fila['DIVISA'] = ($divisa === '') ? null : strtoupper($divisa);
            $filas[] = $fila;
        }
        return ['filas' => $filas, 'errores' => $errores, 'precios_en_cero' => $preciosEnCero, 'leidas' => $leidas];
    } finally {
        fclose($h);
    }
}

/**
 * Reemplaza el tarifario completo desde un CSV (staging + intercambio
 * atómico por RENAME). La opción de refresco del validado no se toca:
 * después de subir un tarifario nuevo hay que correr el refresco de
 * arriba si cambiaron precios o códigos.
 *
 * @param object $conn        Conexión mysqli (o compatible en pruebas).
 * @param string $rutaArchivo Ruta del CSV ya subido (tmp_name).
 * @return array Reporte: leidas, cargadas, errores (lista de
 *               ['linea','cdmess','motivo']), precios_en_cero (lista de
 *               ['linea','cdmess','precio_original'] de los renglones
 *               que venían con guion o precio negativo y se pusieron
 *               en 0), columnas_agregadas (lista de cambios), total
 *               (renglones en tarifario tras el intercambio), respaldo
 *               (true si la tabla anterior quedó en tarifario_respaldo).
 * @throws InvalidArgumentException si el archivo no trae renglones
 *               válidos. Si algo falla antes del intercambio, la tabla
 *               viva queda intacta.
 */
function actualizarTarifarioDesdeCSV($conn, $rutaArchivo)
{
    $parseo = parsearCSVTarifario($rutaArchivo);
    $filas = $parseo['filas'];
    if ($filas === []) {
        throw new InvalidArgumentException(
            'El archivo no trae renglones válidos para cargar: revisa los errores del reporte.'
        );
    }
    $reporte = [
        'leidas' => $parseo['leidas'],
        'cargadas' => 0,
        'errores' => $parseo['errores'],
        'precios_en_cero' => $parseo['precios_en_cero'],
        'columnas_agregadas' => [],
        'total' => 0,
        'respaldo' => false,
    ];

    // 1. Columnas nuevas en la tabla viva (la staging las hereda con
    //    el LIKE de abajo). No toca datos.
    $reporte['columnas_agregadas'] = asegurarColumnasTarifario($conn);

    // 2. Carga a la tabla de staging. Se recrea en cada subida (DROP +
    //    CREATE LIKE de la viva): un intento fallido deja la staging con
    //    la estructura vieja, y con IF NOT EXISTS nunca se corregía —
    //    por eso en el servidor seguía el error de MODELO aunque la
    //    tabla viva ya estaba ensanchada. La staging es desechable: se
    //    vacía en cada subida y nada más la lee.
    $conn->query('DROP TABLE IF EXISTS tarifario_carga');
    $conn->query('CREATE TABLE tarifario_carga LIKE tarifario');
    $stmt = $conn->prepare(
        'INSERT INTO tarifario_carga (CDMESS, PS, CDFAM, CDTIPO, CDAREA, SUBAREA, IDSCOT, AREA, MARCA, PRECIO, DIVISA, STATUS, DESCRIPCION, MODELO) ' .
        'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    try {
        foreach ($filas as $f) {
            $cdmess = $f['CDMESS'];
            $ps = $f['PS'];
            $cdfam = $f['CDFAM'];
            $cdtipo = $f['CDTIPO'];
            $cdarea = $f['CDAREA'];
            $subarea = $f['SUBAREA'];
            $idscot = $f['IDSCOT'];
            $area = $f['AREA'];
            $marca = $f['MARCA'];
            $precio = $f['PRECIO'];
            $divisa = $f['DIVISA'];
            $status = $f['STATUS'];
            $descripcion = $f['DESCRIPCION'];
            $modelo = $f['MODELO'];
            // bind_param exige referencias: se pasan variables, no
            // expresiones (en PHP 8 un cast directo truena).
            $stmt->bind_param(
                'ssssssssssssss',
                $cdmess, $ps, $cdfam, $cdtipo, $cdarea, $subarea, $idscot,
                $area, $marca, $precio, $divisa, $status, $descripcion, $modelo
            );
            if (!$stmt->execute()) {
                throw new RuntimeException(
                    'No se pudo cargar el código ' . $cdmess . ': ' . $stmt->error
                );
            }
            $reporte['cargadas']++;
        }
    } finally {
        $stmt->close();
    }

    // 3. Intercambio atómico: la tabla viva pasa a ser el respaldo y
    //    la staging pasa a ser la viva. Si algo falló antes de aquí,
    //    la viva sigue intacta.
    $conn->query('DROP TABLE IF EXISTS tarifario_respaldo');
    $conn->query('RENAME TABLE tarifario TO tarifario_respaldo, tarifario_carga TO tarifario');
    $reporte['respaldo'] = true;

    // 4. Total en la tabla nueva.
    $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM tarifario');
    $stmt->execute();
    $res = $stmt->get_result();
    $fila = $res ? $res->fetch_assoc() : null;
    $reporte['total'] = (int) ($fila['total'] ?? 0);
    $stmt->close();

    return $reporte;
}

// ========================================================================
// ENTRADA WEB (en CLI el archivo solo define las funciones, para pruebas).
// ========================================================================
if (php_sapi_name() !== 'cli') {
    session_start();
    if (empty($_SESSION['usuario_id'])) {
        header('Location: index.php');
        exit;
    }

    // conexion.php incluye core/db.php (que carga core/config.php) y
    // deja la conexión en $conn, igual que en el resto del cotizador.
    require_once __DIR__ . '/conexion.php';
    set_time_limit(0);

    // Permisos por vista (2026-11-26): solo abre quien tenga acceso a
    // 'actualizar_tarifario_validado' (los admins de permisos siempre).
    // El permiso es por noEmpleado de la cookie, no por id_usuario.
    require_once __DIR__ . '/core/permisos_vistas.php';
    if (!tieneAccesoVista($conn, 'actualizar_tarifario_validado', (int)($_COOKIE['noEmpleado'] ?? 0))) {
        header('Location: index.php');
        exit;
    }

    $error = null;
    $errorAccion = null;
    $reporte = null;
    $reporteSubida = null;
    // Valores del formulario: lo tecleado en el POST si lo hubo, si no
    // los últimos tipos guardados (o vacío si nunca se ha refrescado).
    $tipoMxnForm = '';
    $tipoEurForm = '';
    $areasForm = '';
    try {
        crearTablaConfigTiposCambio($conn);
        // La tabla de áreas se crea sola si no existe y se siembra con
        // las 15 iniciales si está vacía (fuera de la transacción del
        // refresco: un CREATE TABLE haría commit implícito en MySQL).
        crearTablaAreasValidadas($conn);
        sembrarAreasValidadas($conn);
        $areasForm = implode("\n", obtenerAreasValidadas($conn));
        $guardados = obtenerTiposCambioGuardados($conn);
        $tipoMxnForm = formatoTipoCambio($guardados['MXN_USD']);
        $tipoEurForm = formatoTipoCambio($guardados['EUR_USD']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            // Dos formularios en la misma página: el de refresco (el de
            // siempre) y el de subida del CSV (nuevo). Sin 'accion'
            // (página vieja en caché) se asume el refresco.
            $accion = (string) ($_POST['accion'] ?? 'refrescar');
            if ($accion === 'subir_tarifario') {
                $errorAccion = 'subir_tarifario';
                $archivo = $_FILES['archivo_tarifario'] ?? null;
                if ($archivo === null || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException(
                        'No se recibió el archivo CSV: elige el archivo del tarifario y vuelve a intentarlo.'
                    );
                }
                if ((int) ($archivo['size'] ?? 0) <= 0) {
                    throw new InvalidArgumentException('El archivo CSV está vacío.');
                }
                if ((int) $archivo['size'] > 10 * 1024 * 1024) {
                    throw new InvalidArgumentException('El archivo CSV es demasiado grande (máximo 10 MB).');
                }
                $extension = strtolower((string) pathinfo((string) ($archivo['name'] ?? ''), PATHINFO_EXTENSION));
                if ($extension !== 'csv') {
                    throw new InvalidArgumentException('El archivo debe ser un CSV (.csv).');
                }
                $reporteSubida = actualizarTarifarioDesdeCSV($conn, (string) $archivo['tmp_name']);
            } else {
                $errorAccion = 'refrescar';
                $tipoMxnForm = trim((string) ($_POST['tipo_mxn_usd'] ?? ''));
                $tipoEurForm = trim((string) ($_POST['tipo_eur_usd'] ?? ''));
                $areasForm = (string) ($_POST['areas_validadas'] ?? '');
                $tipoMxnUsd = normalizarTipoCambio($tipoMxnForm);
                $tipoEurUsd = normalizarTipoCambio($tipoEurForm);
                if ($tipoMxnUsd === null || $tipoEurUsd === null) {
                    throw new InvalidArgumentException(
                        'Teclea los dos tipos de cambio con el valor del día: deben ser números mayores que 0.'
                    );
                }
                $areas = normalizarAreasTextarea($areasForm);
                if ($areas === []) {
                    throw new InvalidArgumentException(
                        'Agrega al menos un área validada en el textarea: no se puede refrescar sin áreas.'
                    );
                }
                $reporte = refrescarTarifarioValidado($conn, $tipoMxnUsd, $tipoEurUsd, $areas);
                // Solo se guardan los tipos de un refresco exitoso: el
                // próximo formulario se pre-llena con estos.
                guardarTiposCambio($conn, $tipoMxnUsd, $tipoEurUsd);
                $tipoMxnForm = formatoTipoCambio($tipoMxnUsd);
                $tipoEurForm = formatoTipoCambio($tipoEurUsd);
                $areasForm = implode("\n", $areas);
            }
        }
    } catch (Throwable $e) {
        error_log(($errorAccion === 'subir_tarifario' ? 'Subida tarifario CSV: ' : 'Refresco tarifario_validado: ') . $e->getMessage());
        $error = $e->getMessage();
    }
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link rel="icon" type="image/x-icon" href="fav.ico">
        <title>Actualizar tarifario validado | MessIAs</title>
        <link href="css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light">
    <div class="container py-4" style="max-width: 1140px;">
        <h1 class="h4 mb-3">Actualizar tarifario validado</h1>
        <?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert">
                <strong><?php echo ($errorAccion === 'subir_tarifario') ? 'No se pudo subir el tarifario.' : 'No se pudo refrescar.'; ?></strong><br>
                <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>
        <div class="row">
        <div class="col-lg-6">
        <form method="post" class="card card-body bg-white mb-4">
            <input type="hidden" name="accion" value="refrescar">
            <div class="mb-3">
                <label for="tipo_mxn_usd" class="form-label">Tipo de cambio MXN/USD (pesos por 1 dólar)</label>
                <input type="text" inputmode="decimal" class="form-control" id="tipo_mxn_usd" name="tipo_mxn_usd"
                       value="<?php echo htmlspecialchars($tipoMxnForm, ENT_QUOTES, 'UTF-8'); ?>"
                       placeholder="p. ej. 17.20" required>
            </div>
            <div class="mb-3">
                <label for="tipo_eur_usd" class="form-label">Tipo de cambio EUR/USD (dólares por 1 euro)</label>
                <input type="text" inputmode="decimal" class="form-control" id="tipo_eur_usd" name="tipo_eur_usd"
                       value="<?php echo htmlspecialchars($tipoEurForm, ENT_QUOTES, 'UTF-8'); ?>"
                       placeholder="p. ej. 1.08" required>
            </div>
            <p class="text-muted small">Teclea los valores del día. Si ya refrescaste antes, los campos traen los últimos tipos usados.</p>
            <div class="mb-3">
                <label for="areas_validadas" class="form-label">Áreas validadas (una por línea)</label>
                <textarea class="form-control" id="areas_validadas" name="areas_validadas" rows="16" required><?php echo htmlspecialchars($areasForm, ENT_QUOTES, 'UTF-8'); ?></textarea>
                <p class="text-muted small">Solo los códigos de estas áreas entran en tarifario_validado. Para agregar un área nueva, escribe su descripción tal cual está en AREA; para quitarla, borra su línea. El cambio se guarda al refrescar.</p>
            </div>
            <button type="submit" class="btn btn-primary">Actualizar tarifario validado</button>
        </form>
        <?php if ($reporte !== null): ?>
            <div class="alert alert-success" role="alert">
                Refresco completado.
            </div>
            <table class="table table-bordered bg-white">
                <tbody>
                <tr><th scope="row">Nuevos</th><td><?php echo (int) $reporte['nuevos']; ?></td></tr>
                <tr><th scope="row">Actualizados</th><td><?php echo (int) $reporte['actualizados']; ?></td></tr>
                <tr><th scope="row">Sin cambio</th><td><?php echo (int) $reporte['sin_cambio']; ?></td></tr>
                <tr><th scope="row">Desactivados</th><td><?php echo (int) $reporte['desactivados']; ?></td></tr>
                <tr><th scope="row">Desactivados por área</th><td><?php echo (int) $reporte['desactivados_por_area']; ?></td></tr>
                <tr><th scope="row">Áreas validadas usadas</th><td><?php echo count($reporte['areas']); ?></td></tr>
                <tr><th scope="row">Omitidos</th><td><?php echo count($reporte['omitidos']); ?></td></tr>
                <tr><th scope="row">Total en tarifario_validado</th><td><?php echo (int) $reporte['total']; ?></td></tr>
                <tr><th scope="row">Tipo de cambio MXN/USD</th><td><?php echo htmlspecialchars((string) $reporte['tipo_mxn_usd'], ENT_QUOTES, 'UTF-8'); ?> pesos por dólar</td></tr>
                <tr><th scope="row">Tipo de cambio EUR/USD</th><td><?php echo htmlspecialchars((string) $reporte['tipo_eur_usd'], ENT_QUOTES, 'UTF-8'); ?> dólares por euro</td></tr>
                </tbody>
            </table>
            <h2 class="h6 mt-4">Áreas validadas usadas en este refresco (<?php echo count($reporte['areas']); ?>)</h2>
            <p class="small bg-white border rounded p-2"><?php echo htmlspecialchars(implode(', ', $reporte['areas']), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if (!empty($reporte['omitidos'])): ?>
                <h2 class="h6 mt-4">Omitidos (siguen sin sembrarse)</h2>
                <table class="table table-bordered table-sm bg-white">
                    <thead><tr><th>CDMESS</th><th>Motivo</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($reporte['omitidos'], 0, 100) as $o): ?>
                        <tr>
                            <td><?php echo htmlspecialchars((string) $o['cdmess'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $o['motivo'], ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (count($reporte['omitidos']) > 100): ?>
                    <p class="text-muted">... y <?php echo count($reporte['omitidos']) - 100; ?> más.</p>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
        <div class="col-lg-6">
        <h2 class="h5 mb-3">Actualizar tarifario (CSV)</h2>
        <p class="text-muted small">Sube el archivo del tarifario con todos los códigos. Al subirlo se reemplaza el tarifario completo: la tabla actual queda guardada como respaldo (tarifario_respaldo) y la nueva pasa a ser la viva. El archivo debe ser un CSV con encabezado (CDMESS, P-S, CDFAM, CDTIPO, CDAREA, SUBAREA, IDSCOT, AREASCOT, MARCA, PRECIO, DIVISA, STATUS, DESCRIPCION, MODELO); las columnas se leen por nombre, no por posición. Si cambiaron precios o códigos, corre también el refresco de arriba para actualizar el tarifario validado.</p>
        <form method="post" enctype="multipart/form-data" class="card card-body bg-white mb-4">
            <input type="hidden" name="accion" value="subir_tarifario">
            <div class="mb-3">
                <label for="archivo_tarifario" class="form-label">Archivo CSV del tarifario</label>
                <input type="file" class="form-control" id="archivo_tarifario" name="archivo_tarifario" accept=".csv" required>
            </div>
            <button type="submit" class="btn btn-primary">Actualizar tarifario</button>
        </form>
        <?php if ($reporteSubida !== null): ?>
            <div class="alert alert-success" role="alert">
                Tarifario actualizado.
            </div>
            <table class="table table-bordered bg-white">
                <tbody>
                <tr><th scope="row">Renglones leídos del archivo</th><td><?php echo (int) $reporteSubida['leidas']; ?></td></tr>
                <tr><th scope="row">Renglones cargados</th><td><?php echo (int) $reporteSubida['cargadas']; ?></td></tr>
                <tr><th scope="row">Renglones con error (descartados)</th><td><?php echo count($reporteSubida['errores']); ?></td></tr>
                <tr><th scope="row">Precios puestos en 0</th><td><?php echo count($reporteSubida['precios_en_cero']); ?></td></tr>
                <tr><th scope="row">Total en tarifario</th><td><?php echo (int) $reporteSubida['total']; ?></td></tr>
                <tr><th scope="row">Respaldo de la tabla anterior</th><td><?php echo $reporteSubida['respaldo'] ? 'Sí (tarifario_respaldo)' : 'No'; ?></td></tr>
                </tbody>
            </table>
            <?php if (!empty($reporteSubida['columnas_agregadas'])): ?>
                <h2 class="h6 mt-4">Cambios en la tabla</h2>
                <ul class="small bg-white border rounded p-3 ps-4">
                    <?php foreach ($reporteSubida['columnas_agregadas'] as $cambio): ?>
                        <li><?php echo htmlspecialchars((string) $cambio, ENT_QUOTES, 'UTF-8'); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($reporteSubida['precios_en_cero'])): ?>
                <h2 class="h6 mt-4">Precios puestos en 0 (el archivo traía guion o negativo)</h2>
                <table class="table table-bordered table-sm bg-white">
                    <thead><tr><th>Línea</th><th>CDMESS</th><th>Precio original</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($reporteSubida['precios_en_cero'], 0, 100) as $o): ?>
                        <tr>
                            <td><?php echo (int) $o['linea']; ?></td>
                            <td><?php echo htmlspecialchars((string) $o['cdmess'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $o['precio_original'], ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (count($reporteSubida['precios_en_cero']) > 100): ?>
                    <p class="text-muted">... y <?php echo count($reporteSubida['precios_en_cero']) - 100; ?> más.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($reporteSubida['errores'])): ?>
                <h2 class="h6 mt-4">Renglones descartados</h2>
                <table class="table table-bordered table-sm bg-white">
                    <thead><tr><th>Línea</th><th>CDMESS</th><th>Motivo</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($reporteSubida['errores'], 0, 100) as $o): ?>
                        <tr>
                            <td><?php echo (int) $o['linea']; ?></td>
                            <td><?php echo htmlspecialchars((string) $o['cdmess'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $o['motivo'], ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (count($reporteSubida['errores']) > 100): ?>
                    <p class="text-muted">... y <?php echo count($reporteSubida['errores']) - 100; ?> más.</p>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
        </div>
        <a href="monitor_precios_v2.php" class="btn btn-outline-secondary mt-3">Volver al monitor</a>
    </div>
    </body>
    </html>
    <?php
}
