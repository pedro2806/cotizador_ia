<?php
/**
 * ========================================================================
 * MÓDULO: BÚSQUEDA SEMÁNTICA POR EMBEDDINGS
 * ========================================================================
 * Complementa (no reemplaza) la búsqueda por SQL de core/historial.php.
 * La búsqueda SQL (MATCH/LIKE) encuentra coincidencias de texto; esta
 * encuentra coincidencias de SIGNIFICADO — útil cuando el usuario describe
 * el mismo servicio/equipo con palabras distintas a como quedó capturado
 * en el histórico.
 *
 * Requiere la tabla embeddings_historial:
 *
 *   CREATE TABLE embeddings_historial (
 *       cdmess VARCHAR(50) NOT NULL PRIMARY KEY,
 *       descripcion TEXT NOT NULL,
 *       embedding LONGTEXT NOT NULL,   -- JSON: arreglo de floats
 *       actualizado_en DATETIME NOT NULL,
 *       KEY idx_actualizado (actualizado_en)
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 *
 * Y se llena corriendo `php embeddings_worker.php` (una vez, y de ahí en
 * adelante cada que quieras que absorba cotizaciones nuevas).
 */

/**
 * Pide a Ollama el vector de embedding para un texto. Devuelve null si el
 * modelo de embeddings no está disponible/instalado o si hubo timeout —
 * en ese caso el llamador debe simplemente no usar candidatos semánticos,
 * nunca tronar la búsqueda por esto.
 */
function obtenerEmbedding($texto) {
    $texto = trim((string) $texto);
    if ($texto === '') return null;

    $ch = curl_init(EMBEDDING_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => EMBEDDING_MODEL,
        'prompt' => $texto
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, EMBEDDING_TIMEOUT);

    $res = curl_exec($ch);
    $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_errno = curl_errno($ch);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($res === false) {
        $motivo = ($curl_errno === CURLE_OPERATION_TIMEDOUT)
            ? "TIMEOUT (límite: " . EMBEDDING_TIMEOUT . "s)"
            : "error de conexión (errno $curl_errno): $curl_error";
        error_log("Embeddings [" . EMBEDDING_MODEL . "] $motivo");
        return null;
    }

    if ($httpcode != 200) {
        error_log("Embeddings [" . EMBEDDING_MODEL . "] HTTP $httpcode | body: " . substr((string) $res, 0, 300)
            . " -- ¿instalaste el modelo? Corre: ollama pull " . EMBEDDING_MODEL);
        return null;
    }

    $data = json_decode($res, true);
    return $data['embedding'] ?? null;
}

/**
 * Similitud coseno entre dos vectores (rango -1 a 1; 1 = idénticos en
 * significado, 0 = sin relación).
 */
function similitudCoseno(array $a, array $b) {
    $n = min(count($a), count($b));
    if ($n === 0) return 0.0;

    $dot = 0.0; $magA = 0.0; $magB = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dot += $a[$i] * $b[$i];
        $magA += $a[$i] * $a[$i];
        $magB += $b[$i] * $b[$i];
    }
    if ($magA <= 0 || $magB <= 0) return 0.0;

    return $dot / (sqrt($magA) * sqrt($magB));
}

/**
 * Busca semánticamente entre los embeddings ya calculados y guardados.
 * Devuelve resultados en el MISMO formato que las consultas SQL de
 * historial.php (CDMESS, descripcion, precio_promedio), listos para
 * mezclarse con esos resultados antes de pasarlos a filtrarOpcionesConOllama().
 *
 * $umbral_minimo filtra ruido: por debajo de ~0.5-0.55 de similitud coseno
 * el "parecido" ya no suele ser confiable con nomic-embed-text.
 *
 * Con $idclte, solo se consideran claves que ese cliente ya cotizó, el
 * precio promedio sale únicamente de sus cotizaciones y el umbral sube a 0.60.
 */
function buscarSemanticamente($busqueda, $conn, $idclte = null, $top_n = 10, $umbral_minimo = 0.55) {
    try {
        $emb_busqueda = obtenerEmbedding($busqueda);
        if ($emb_busqueda === null) {
            return [];
        }

        // Se filtra ANTES de calcular similitud y recortar a $top_n: si se
        // filtrara después, los 10 más parecidos podrían ser todos de claves
        // que el cliente nunca cotizó y no quedaría ninguno.
        $claves_cliente = null;
        if ($idclte !== null) {
            $stmt = $conn->prepare(
                "SELECT DISTINCT TRIM(ci.CDMESS) AS CDMESS
                 FROM cotizaciones_items ci
                 INNER JOIN cotizaciones c ON ci.IDCOTIZA = c.IDCOTIZA
                 WHERE c.IDCLTE = ? AND ci.PRECIO_VENTA > 0 AND ci.CANT > 0"
            );
            $stmt->bind_param('i', $idclte);
            $stmt->execute();
            $claves_cliente = array_flip(array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'CDMESS'));
            $stmt->close();
            if (empty($claves_cliente)) return [];

            // Umbral más estricto con cliente: si nunca cotizó algo realmente
            // parecido, buscando solo entre sus claves salían coincidencias
            // débiles que sin filtro quedaban tapadas por mejores (ej. "CMM
            // Zeiss DuraMax" para "durómetro", con 0.578).
            $umbral_minimo = max($umbral_minimo, 0.60);
        }

        // Stream the table: buffering every JSON vector can exceed PHP's
        // memory limit once the embeddings table grows.
        // Solo códigos activos en el tarifario: la búsqueda SQL ya los
        // exige (t.STATUS = 'ACTIVE') y sin este JOIN un código dado de
        // baja (o que nunca estuvo en el tarifario) se colaba por vía
        // semántica y mezclarCandidatos() lo ponía primero (caso S12-50
        // para "calibración de cmm": 1 renglón en el histórico, sin fila
        // en tarifario, con embedding). Se filtra ANTES de calcular
        // similitud, igual que el filtro de cliente, para no gastar el
        // top_n en códigos que no se pueden cotizar.
        $res = $conn->query(
            "SELECT e.cdmess, e.descripcion, e.embedding FROM embeddings_historial e
             INNER JOIN tarifario t ON e.cdmess = t.CDMESS AND t.STATUS = 'ACTIVE'",
            MYSQLI_USE_RESULT
        );
        if (!$res) return [];

        $candidatos = [];
        $max_candidatos = max(1, $top_n);
        while ($row = $res->fetch_assoc()) {
            if ($claves_cliente !== null && !isset($claves_cliente[trim($row['cdmess'])])) continue;

            $vector = json_decode($row['embedding'], true);
            if (!is_array($vector)) continue;

            $sim = similitudCoseno($emb_busqueda, $vector);
            if ($sim >= $umbral_minimo) {
                $candidato = [
                    'cdmess' => $row['cdmess'],
                    'descripcion' => $row['descripcion'],
                    'similitud' => $sim
                ];
                if (count($candidatos) < $max_candidatos) {
                    $candidatos[] = $candidato;
                    continue;
                }

                $indice_menor = 0;
                foreach ($candidatos as $indice => $existente) {
                    if ($existente['similitud'] < $candidatos[$indice_menor]['similitud']) {
                        $indice_menor = $indice;
                    }
                }
                if ($sim > $candidatos[$indice_menor]['similitud']) {
                    $candidatos[$indice_menor] = $candidato;
                }
            }
        }
        $res->free();

        if (empty($candidatos)) return [];

        usort($candidatos, fn($a, $b) => $b['similitud'] <=> $a['similitud']);

        // La tabla de embeddings no guarda precio (cambia con el tiempo y
        // no queremos que se desactualice ahí); lo traemos fresco de
        // cotizaciones_items para los CDMESS que sí encontramos por significado.
        $cdmess_list = array_column($candidatos, 'cdmess');
        $placeholders = implode(',', array_fill(0, count($cdmess_list), '?'));
        $params = $cdmess_list;
        $types = str_repeat('s', count($cdmess_list));

        $join_cliente = '';
        $filtro_cliente = '';
        if ($idclte !== null) {
            $join_cliente = ' INNER JOIN cotizaciones c ON ci.IDCOTIZA = c.IDCOTIZA';
            $filtro_cliente = ' AND c.IDCLTE = ?';
            $params[] = $idclte;
            $types .= 'i';
        }

        $sql = "SELECT TRIM(ci.CDMESS) as CDMESS, ROUND(AVG(ci.PRECIO_VENTA/ci.CANT), 2) as precio_promedio
                FROM cotizaciones_items ci{$join_cliente}
                WHERE TRIM(ci.CDMESS) IN ($placeholders) AND ci.PRECIO_VENTA > 0 AND ci.CANT > 0{$filtro_cliente}
                GROUP BY TRIM(ci.CDMESS)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();

        $precios = [];
        $r = $stmt->get_result();
        while ($row = $r->fetch_assoc()) {
            $precios[$row['CDMESS']] = $row['precio_promedio'];
        }
        $stmt->close();

        $resultado = [];
        foreach ($candidatos as $c) {
            $cd = trim($c['cdmess']);
            // Si ya no tiene historial de precio vigente (item descontinuado,
            // etc.), lo descartamos: de nada sirve sugerir algo sin precio real.
            if (!isset($precios[$cd])) continue;
            $resultado[] = [
                'CDMESS' => $cd,
                'descripcion' => $c['descripcion'],
                'precio_promedio' => $precios[$cd]
            ];
        }

        return $resultado;
    } catch (Throwable $e) {
        // Típicamente: la tabla embeddings_historial todavía no existe
        // porque no se ha corrido la migración/backfill. No debe tronar
        // la búsqueda normal por esto.
        error_log('buscarSemanticamente: ' . $e->getMessage());
        return [];
    }
}

/**
 * R1 — Mezcla candidatos de SQL con candidatos semánticos, sin duplicar
 * CDMESS (si SQL ya lo encontró, se queda con esa versión — tiene el precio
 * más fresco calculado en la misma consulta).
 *
 * Antes lo semántico iba siempre al final, detrás de los 25 de SQL, así
 * que casi nunca llegaba al filtro de Ollama. Ahora, si hay acción
 * (p. ej. 'calibracion'), los candidatos semánticos que la contienen van
 * PRIMERO (en su orden de similitud), luego el resto de SQL en su orden
 * de relevancia, y al final los semánticos restantes. Sin acción, el
 * orden es el de antes: SQL primero, semánticos después.
 */
function mezclarCandidatos(array $resultadosSql, array $resultadosSemanticos, $accion = null) {
    $vistos = [];
    $combinados = [];

    $sql_por_cd = [];
    foreach ($resultadosSql as $fila) {
        $cd = trim($fila['CDMESS'] ?? '');
        if ($cd === '' || isset($sql_por_cd[$cd])) continue;
        $sql_por_cd[$cd] = $fila;
    }

    $accion_norm = ($accion !== null && $accion !== '' && function_exists('normalizarTextoPlano'))
        ? normalizarTextoPlano($accion) : null;
    $contiene_accion = static function ($descripcion) use ($accion_norm) {
        if ($accion_norm === null || $accion_norm === '') return false;
        $desc = function_exists('normalizarTextoPlano')
            ? normalizarTextoPlano($descripcion) : strtolower((string) $descripcion);
        return strpos($desc, $accion_norm) !== false;
    };

    $emitir = static function ($fila) use (&$vistos, &$combinados) {
        $cd = trim($fila['CDMESS'] ?? '');
        if ($cd === '' || isset($vistos[$cd])) return;
        $vistos[$cd] = true;
        $combinados[] = $fila;
    };

    // 1. Semánticos que coinciden con la acción, en orden de similitud.
    //    Si SQL ya tiene esa clave, se emite la versión SQL (precio fresco).
    foreach ($resultadosSemanticos as $fila) {
        if (!$contiene_accion($fila['descripcion'] ?? '')) continue;
        $cd = trim($fila['CDMESS'] ?? '');
        $emitir($sql_por_cd[$cd] ?? $fila);
    }

    // 2. El resto de SQL, en su orden de relevancia.
    foreach ($resultadosSql as $fila) {
        $emitir($fila);
    }

    // 3. Semánticos restantes, en orden de similitud.
    foreach ($resultadosSemanticos as $fila) {
        $emitir($fila);
    }

    return $combinados;
}

/**
 * Calcula embeddings para los CDMESS del histórico que aún no tienen uno
 * guardado (o cuya descripción cambió). Pensado para correrse por lotes
 * desde el script CLI embeddings_worker.php — NO en cada búsqueda, porque
 * pedirle un embedding a Ollama tarda; se hace una sola vez por CDMESS y
 * se reutiliza siempre desde la tabla.
 *
 * @return array{procesados:int, fallidos:int, restantes:int}
 */
function regenerarEmbeddingsFaltantes($conn, $lote = 25) {
    $sql = "SELECT TRIM(ci.CDMESS) as CDMESS, MAX(ci.DESCRIPCION) as descripcion
            FROM cotizaciones_items ci
            LEFT JOIN embeddings_historial e ON TRIM(ci.CDMESS) = e.cdmess
            WHERE e.cdmess IS NULL
              AND ci.CDMESS IS NOT NULL AND ci.CDMESS != ''
              AND ci.DESCRIPCION IS NOT NULL AND ci.DESCRIPCION != ''
            GROUP BY TRIM(ci.CDMESS)
            LIMIT ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $lote);
    $stmt->execute();
    $pendientes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $procesados = 0;
    $fallidos = 0;

    $insert = $conn->prepare(
        "INSERT INTO embeddings_historial (cdmess, descripcion, embedding, actualizado_en)
         VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion), embedding = VALUES(embedding), actualizado_en = NOW()"
    );

    foreach ($pendientes as $row) {
        $vector = obtenerEmbedding($row['descripcion']);
        if ($vector === null) {
            $fallidos++;
            continue;
        }
        $json_vector = json_encode($vector);
        $insert->bind_param('sss', $row['CDMESS'], $row['descripcion'], $json_vector);
        $insert->execute();
        $procesados++;
    }
    $insert->close();

    $res = $conn->query(
        "SELECT COUNT(DISTINCT TRIM(ci.CDMESS)) as total
         FROM cotizaciones_items ci
         LEFT JOIN embeddings_historial e ON TRIM(ci.CDMESS) = e.cdmess
         WHERE e.cdmess IS NULL AND ci.CDMESS IS NOT NULL AND ci.CDMESS != ''"
    );
    $restantes = $res ? (int) $res->fetch_assoc()['total'] : 0;

    return ['procesados' => $procesados, 'fallidos' => $fallidos, 'restantes' => $restantes];
}
