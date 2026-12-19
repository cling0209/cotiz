<?php

return [
    'empresa_nombre' => env('COTIZ_EMPRESA_NOMBRE', 'Comercializadora Reicol SPA'),
    'empresa_rut' => env('COTIZ_EMPRESA_RUT', '76.356.855-5'),
    // RUTs del grupo Reicol / Romulo (reportes de productos ganados en Compra Ágil).
    'reicol_rut' => env('COTIZ_REICOL_RUT', '76.356.855-5'),
    'romulo_rut' => env('COTIZ_ROMULO_RUT', '76.185.139-K'),
    'empresa_correo' => env('COTIZ_EMPRESA_CORREO', 'barbaram@reicol.cl'),
    'empresa_fono' => env('COTIZ_EMPRESA_FONO', '+56 9 9044 5886'),
    'empresa_direccion' => env('COTIZ_EMPRESA_DIRECCION', 'Santa Carolina Parcela 14-A Lampa, Santiago'),
    'empresa_cuenta' => env('COTIZ_EMPRESA_CUENTA', 'Banco Estado Cta.Cte. 3854418'),
    'codigo_bodega' => env('COTIZ_CODIGO_BODEGA', '01'),
    'concepto_bodega' => env('COTIZ_CONCEPTO_BODEGA', '26'),
    'codigo_proveedor' => env('COTIZ_CODIGO_PROVEEDOR', '76185139'),
    'factor_precio_venta' => (float) env('COTIZ_FACTOR_PRECIO_VENTA', 1.22),
    /*
     * NV Softland mensual (reporte Productos proveedor seleccionado → Generar nota).
     * Precio unitario = (monto acumulado × factor) ÷ cantidad. Cabecera fija vía config.
     */
    'nv_transferencia' => [
        'codigo_cliente' => env('COTIZ_NV_TRANSFERENCIA_CODIGO_CLIENTE', '76356855'),
        'nombre_cliente' => env(
            'COTIZ_NV_TRANSFERENCIA_NOMBRE_CLIENTE',
            'Comercializadora Reicol SPA'
        ),
        'codigo_vendedor' => env('COTIZ_NV_TRANSFERENCIA_CODIGO_VENDEDOR', '98'),
        'codigo_lista' => env('COTIZ_NV_TRANSFERENCIA_CODIGO_LISTA', '01'),
        'codigo_contacto' => env('COTIZ_NV_TRANSFERENCIA_CODIGO_CONTACTO', '002'),
        'descripcion_plantilla' => env(
            'COTIZ_NV_TRANSFERENCIA_DESCRIPCION',
            'Compras en Romulo Vendidas en Reicol {periodo}'
        ),
        'factor_default' => (float) env('COTIZ_NV_TRANSFERENCIA_FACTOR', 1.05),
    ],
    // Prefijo fijo del código de cotizaciones internas (no Mercado Público).
    'cotizacion_interna_prefijo' => env('COTIZ_COTIZACION_INTERNA_PREFIJO', 'CM-'),
    // Primer número Softland (archivo TXT del detalle); si ya hay notas mayores, sigue desde el máximo.
    'nota_softland_inicio' => (int) env('COTIZ_NOTA_SOFTLAND_INICIO', 10000),
    // Factor por región al importar Compra Ágil / Oportunidades (editable después en la nota).
    'factor_precio_venta_rm' => (float) env('COTIZ_FACTOR_PRECIO_VENTA_RM', 1.22),
    'factor_precio_venta_otras' => (float) env('COTIZ_FACTOR_PRECIO_VENTA_OTRAS', 1.30),
    // Comisiones Compra Ágil (solo informe):
    // - costo = (venta − DEX) ÷ factor zona; venta_1.2 = costo × factor_base; utilidad = venta_1.2 − costo − flete maestro.
    // - Comisión (columna histórica): porcentaje × utilidad, o comision_porcentaje del usuario × venta_1.2.
    // - Costo real = precio costo × cantidad. Venta sin flete = redondeo(costo real × factor_base).
    //   Flete = venta − venta sin flete (para cuadrar). Utilidad real = venta sin flete − costo real.
    //   Comisión (utilidad) = % (usuario o default) × utilidad.
    //   A pagar = comisión + pago. El informe muestra ese total dos veces.
    //   El resumen suma las notas ganadas de esa zona (el detalle cuadra al agrupar por ejecutivo y zona).
    // - Líneas excluir_comision y flete DEX/maestro se reflejan en el detalle.
    'comisiones' => [
        'factor_base' => (float) env('COTIZ_COMISIONES_FACTOR_BASE', 1.2),
        'porcentaje' => (float) env('COTIZ_COMISIONES_PORCENTAJE', 0.20),
        'pago_fijo' => (int) env('COTIZ_COMISIONES_PAGO_FIJO', 10000),
    ],

    // Días hábiles sugeridos por región (editable en la nota).
    'diashabiles_rm' => (int) env('COTIZ_DIASHABILES_RM', 5),
    'diashabiles_otras' => (int) env('COTIZ_DIASHABILES_OTRAS', 10),
    // Umbral (meses) para marcar prod_valor_fecha en rojo (cotización y recepción Agile). Legacy: AGILERECEPCION_PROD_VALOR_FECHA_MESES.
    'prod_valor_fecha_meses' => (int) env('COTIZ_PROD_VALOR_FECHA_MESES', 3),
    // Tope de Word / Excel / PDF al analizar materiales (alineado con PHP upload_max_filesize).
    'materiales_import' => [
        'max_archivo_mb' => max(1, (int) env('COTIZ_MATERIALES_IMPORT_MAX_MB', 50)),
    ],
    // Default histórico; en pantalla se usa App\Support\ListadoPorPagina (20/40/60 + sesión).
    'listado_por_pagina' => (int) env('COTIZ_LISTADO_POR_PAGINA', 20),
    'listado_por_pagina_opciones' => [20, 40, 60],

    // Recepción / consulta (apinota.php, apiconsulta.php) y destino del relay
    'sistema' => env('COTIZ_SISTEMA', env('APP_NAME', 'Cotiz')),
    'api_usuario' => [
        'url' => env('COTIZ_API_USUARIO_URL', ''),
    ],
    'api_organismo_observacion' => [
        // Si vacío, se deriva de COTIZ_API_USUARIO_URL (.../usuario → .../organismo-observacion).
        'url' => env('COTIZ_API_ORGANISMO_OBSERVACION_URL', ''),
    ],
    'api_maeprod_frase' => [
        // Si vacío, se deriva de COTIZ_API_USUARIO_URL (.../usuario → .../maeprod-frase).
        'url' => env('COTIZ_API_MAEPROD_FRASE_URL', ''),
    ],
    'api_palabra_clave' => [
        // Legacy: ya no se sincronizan palabras clave al par.
        // Si vacío, se deriva de COTIZ_API_USUARIO_URL (.../usuario → .../palabra-clave).
        'url' => env('COTIZ_API_PALABRA_CLAVE_URL', ''),
    ],
    'api_oportunidad_encontrada' => [
        // Si vacío, se deriva de COTIZ_API_USUARIO_URL (.../usuario → .../oportunidad-encontrada).
        'url' => env('COTIZ_API_OPORTUNIDAD_ENCONTRADA_URL', ''),
        // Tras búsqueda/vinculación: espera tras wake /up antes de reenviar pendientes (Render free cold start).
        'sync_wake_espera_seg' => max(0, min(120, (int) env('COTIZ_OPORTUNIDAD_SYNC_WAKE_ESPERA_SEG', 25))),
        // Despertar y esperar activo: poll a /up hasta que responda 200 antes de enviar.
        'sync_wake_poll_max_seg' => max(0, min(120, (int) env('COTIZ_OPORTUNIDAD_SYNC_WAKE_POLL_MAX_SEG', 40))),
        'sync_wake_poll_intervalo_seg' => max(1, min(30, (int) env('COTIZ_OPORTUNIDAD_SYNC_WAKE_POLL_INTERVALO_SEG', 3))),
        // Pausa entre lotes al reenviar al par (evita 429 rate limit).
        'sync_pausa_lote_ms' => max(0, min(10000, (int) env('COTIZ_OPORTUNIDAD_SYNC_PAUSA_LOTE_MS', 1000))),
        // Tamaño de lote para la sincronización por lotes con progreso visible en el frontend.
        'sync_batch_size' => max(1, min(50, (int) env('COTIZ_OPORTUNIDAD_SYNC_BATCH_SIZE', 5))),
        // Reintentos por lote ante 429 (rate limit), con backoff.
        'sync_reintentos_429' => max(0, min(10, (int) env('COTIZ_OPORTUNIDAD_SYNC_REINTENTOS_429', 3))),
        'sync_backoff_429_seg' => max(1, min(60, (int) env('COTIZ_OPORTUNIDAD_SYNC_BACKOFF_429_SEG', 3))),
        // Timeout corto al pedir un vínculo ya procesado al par (Productos / Ir a cotizar).
        'consultar_vinculo_timeout_seg' => max(3, min(60, (int) env('COTIZ_OPORTUNIDAD_CONSULTAR_VINCULO_TIMEOUT_SEG', 12))),
    ],
    'api_nota' => [
        'url' => env('COTIZ_API_NOTA_URL', ''),
        'user' => env('COTIZ_API_NOTA_USER', ''),
        'password' => env('COTIZ_API_NOTA_PASSWORD', ''),
        // URL remota apiconsulta (satélite → central). Vacío = no consulta externa.
        'consulta_nro_cotizacion' => env(
            'COTIZ_API_CONSULTA_NRO_COTIZACION',
            env('COTIZ_AGILE_API_NOTA_CONS', '')
        ),
        // Consulta duplicados en sitio par (Render free: wake /up + reintentos ~2–3 min)
        'consulta_par_timeout' => (int) env('COTIZ_CONSULTA_PAR_TIMEOUT', 15),
        'consulta_par_max_intentos' => max(1, (int) env('COTIZ_CONSULTA_PAR_MAX_INTENTOS', 30)),
        'consulta_par_espera_segundos' => max(1, (int) env('COTIZ_CONSULTA_PAR_ESPERA_SEGUNDOS', 5)),
        'consulta_par_mensaje_iniciando' => env(
            'COTIZ_CONSULTA_PAR_MENSAJE_INICIANDO',
            'Levantando servicio del otro sitio, espere unos momentos…',
        ),
    ],

    // Envío desde listado (notaventalis → apinotaenvio.php o relay interno)
    'api_nota_envio' => [
        'url' => env('COTIZ_API_NOTA_ENVIO_URL', ''),
        'user' => env('COTIZ_API_NOTA_ENVIO_USER', ''),
        'password' => env('COTIZ_API_NOTA_ENVIO_PASSWORD', ''),
    ],

    'buscar_productos_limite' => (int) env('COTIZ_BUSCAR_PRODUCTOS_LIMITE', 50),
    'buscar_productos_min_chars' => (int) env('COTIZ_BUSCAR_PRODUCTOS_MIN_CHARS', 2),
    'buscar_productos_debounce_ms' => (int) env('COTIZ_BUSCAR_PRODUCTOS_DEBOUNCE_MS', 250),
    'buscar_productos_max_limite' => (int) env('COTIZ_BUSCAR_PRODUCTOS_MAX_LIMITE', 50),
    'buscar_productos_candidatos_max' => (int) env('COTIZ_BUSCAR_PRODUCTOS_CANDIDATOS_MAX', 250),
    'buscar_productos_puntaje_minimo' => (int) env('COTIZ_BUSCAR_PRODUCTOS_PUNTAJE_MINIMO', 55),
    'buscar_productos_score_php_minimo' => (int) env('COTIZ_BUSCAR_PRODUCTOS_SCORE_PHP_MINIMO', 5000),

    /*
     * Búsqueda semántica (pgvector). Proveedor: local (contenedor HTTP en VPS) o gemini.
     * Cada instancia (Reicol/Romulo) tiene su propia BD: migrar y cotiz:maeprod-embeddings en ambas.
     */
    'busqueda_vectores' => [
        'habilitado' => filter_var(env('COTIZ_BUSQUEDA_VECTORES', true), FILTER_VALIDATE_BOOL),
        'provider' => strtolower(trim((string) env('COTIZ_EMBEDDING_PROVIDER', 'local'))),
        'url' => rtrim(trim((string) env('COTIZ_EMBEDDING_URL', 'http://host.docker.internal:8091')), '/'),
        'modelo' => env(
            'COTIZ_EMBEDDING_MODEL',
            strtolower(trim((string) env('COTIZ_EMBEDDING_PROVIDER', 'local'))) === 'gemini'
                ? 'gemini-embedding-001'
                : 'intfloat/multilingual-e5-small'
        ),
        'dimension' => max(64, min(3072, (int) env(
            'COTIZ_EMBEDDING_DIMENSION',
            strtolower(trim((string) env('COTIZ_EMBEDDING_PROVIDER', 'local'))) === 'gemini' ? 768 : 384
        ))),
        'task_type' => env('COTIZ_EMBEDDING_TASK_TYPE', ''),
        'task_document' => env('COTIZ_EMBEDDING_TASK_DOCUMENT', 'RETRIEVAL_DOCUMENT'),
        'task_query' => env('COTIZ_EMBEDDING_TASK_QUERY', 'RETRIEVAL_QUERY'),
        'timeout_seg' => max(10, min(120, (int) env('COTIZ_EMBEDDING_TIMEOUT_SEG', 30))),
        'top_k' => max(5, min(80, (int) env('COTIZ_BUSQUEDA_VECTORES_TOP_K', 30))),
        'boost_score' => (float) env('COTIZ_BUSQUEDA_VECTORES_BOOST_SCORE', 200000),
        // Distancia coseno pgvector (<=>): menor = más parecido. ~0,25–0,35 suele ser buen match.
        'max_distancia_coseno' => (float) env('COTIZ_BUSQUEDA_VECTORES_MAX_DIST', 0.42),
        'cache_consulta_seg' => max(60, (int) env('COTIZ_BUSQUEDA_VECTORES_CACHE_SEG', 3600)),
        // Backfill masivo: un job procesa N SKUs y se re-encola solo si llenó el lote.
        'backfill_por_job' => max(10, min(500, (int) env('COTIZ_EMBEDDING_BACKFILL_POR_JOB', 150))),
        'backfill_sleep_ms' => max(0, min(5000, (int) env('COTIZ_EMBEDDING_BACKFILL_SLEEP_MS', 150))),
        'backfill_pausa_entre_jobs_seg' => max(1, min(120, (int) env('COTIZ_EMBEDDING_BACKFILL_PAUSA_SEG', 3))),
        'backfill_pausa_sin_ok_seg' => max(30, min(600, (int) env('COTIZ_EMBEDDING_BACKFILL_PAUSA_SIN_OK_SEG', 120))),
        'backfill_queue' => trim((string) env('COTIZ_EMBEDDING_BACKFILL_QUEUE', 'embeddings')),
    ],

    /*
     * Términos intercambiables entre licitación/adjunto y nombre en maeprod.
     * Cada grupo: misma familia lógica, búsqueda ampliada y sin conflicto entre sí.
     * - familia: etiqueta interna (opcional; por defecto el primer término).
     * - terminos: palabras equivalentes (mayúsculas en config; se normalizan al usar).
     * Agregar grupos aquí; no hace falta tocar MaeprodBusquedaSimilitudService.
     */
    'busqueda_equivalencias' => [
        [
            'familia' => 'REGLA',
            'terminos' => ['REGLA', 'REGLAS', 'GEOMETRICO', 'GEOMETRICA', 'GEOMETRICOS', 'GEOMETRICAS', 'GEOMETRIA'],
        ],
        [
            'familia' => 'MARCADOR',
            'terminos' => ['MARCADOR', 'MARCADORES', 'PERMANENTE', 'PERMANENTES'],
        ],
        [
            'familia' => 'GOMA_EVA',
            'terminos' => ['FOAMI', 'GOMA', 'EVA'],
        ],
        // Sinónimos de búsqueda: no arman familia ni anulan el conflicto (flúor ≠ cinta fluorescente).
        [
            'solo_busqueda' => true,
            'terminos' => ['FLUOR', 'FLUORESCENTE', 'FLUORESCENTES'],
        ],
    ],

    'import' => [
        'background' => filter_var(env('MAEPROD_IMPORT_BACKGROUND', true), FILTER_VALIDATE_BOOL),
        // Defaults de carga masiva maeprod (la UI puede sobreescribir por importación).
        'allow_create' => filter_var(env('MAEPROD_IMPORT_ALLOW_CREATE', true), FILTER_VALIDATE_BOOL),
        'updatable_fields' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'MAEPROD_IMPORT_UPDATABLE_FIELDS',
                'nombre,familia,precio,costo,nombre_archivo,gramaje,stock,softland',
            )),
        ))),
    ],

    // OCR de PDF escaneado (pdftoppm + tesseract). Bajar dpi/max_pages si el
    // servidor tiene poca CPU; psm 4 es el que conserva una fila por línea.
    'ocr' => [
        'dpi' => max(100, min(600, (int) env('COTIZ_OCR_DPI', 300))),
        'max_pages' => max(1, min(50, (int) env('COTIZ_OCR_MAX_PAGES', 15))),
        'psm' => max(0, min(13, (int) env('COTIZ_OCR_PSM', 4))),
        // Recorte columna izquierda (producto+cantidad) en tablas solicitud de pedido.
        'crop_left_percent_tabla' => max(40, min(75, (int) env('COTIZ_OCR_CROP_LEFT_TABLA', 58))),
    ],

    // Mistral OCR (tablas HTML + anotación JSON guiada por columnas del usuario).
    'mistral_ocr' => [
        'enabled' => filter_var(env('COTIZ_MISTRAL_OCR_ENABLED', true), FILTER_VALIDATE_BOOL),
        'api_key' => (string) (env('COTIZ_MISTRAL_API_KEY') ?: env('MISTRAL_API_KEY', '')),
        'model' => env('COTIZ_MISTRAL_OCR_MODEL', 'mistral-ocr-latest'),
        'endpoint' => rtrim((string) env('COTIZ_MISTRAL_OCR_ENDPOINT', 'https://api.mistral.ai/v1/ocr'), '/'),
        'timeout' => max(30, min(300, (int) env('COTIZ_MISTRAL_OCR_TIMEOUT', 240))),
        // Extracción estructurada (document_annotation) con prompt + columnas del usuario.
        'annotation_enabled' => filter_var(env('COTIZ_MISTRAL_OCR_ANNOTATION', true), FILTER_VALIDATE_BOOL),
    ],

    // Google Gemini (AI Studio, capa gratuita) para «Cotizar con IA» en la nota.
    // Sin cuota disponible (429) se vincula solo con reglas y se avisa al usuario.
    'gemini' => [
        'api_key' => (string) env('GEMINI_API_KEY', ''),
        // Key de un proyecto con facturación: solo se usa si la gratuita falla, y directo en la búsqueda web.
        'api_key_pago' => (string) env('GEMINI_API_KEY_PAGO', ''),
        // Llamadas pagadas por mes calendario; 0 = sin tope.
        'pago_max_mes' => max(0, (int) env('COTIZ_GEMINI_PAGO_MAX_MES', 300)),
        'model' => env('COTIZ_GEMINI_MODEL', 'gemini-3.8-flash'),
        // Si el principal responde 503/429/404 se prueba el siguiente (la cuota gratuita es por modelo).
        'modelos_respaldo' => array_values(array_filter(array_map('trim', explode(',', (string) env('COTIZ_GEMINI_MODELOS_RESPALDO', 'gemini-3.7-flash,gemini-3.5-flash'))))),
        'reintento_espera_ms' => max(0, (int) env('COTIZ_GEMINI_REINTENTO_ESPERA_MS', 2500)),
        'endpoint' => rtrim((string) env('COTIZ_GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta'), '/'),
        'timeout' => max(20, min(300, (int) env('COTIZ_GEMINI_TIMEOUT', 120))),
        // Búsqueda web (Google Search grounding) para referencias sin vínculo en el maestro.
        'busqueda_web' => filter_var(env('COTIZ_GEMINI_BUSQUEDA_WEB', true), FILTER_VALIDATE_BOOL),
        // Sodimac vía Gemini (costosa y poco útil). Con Mercado Libre API activa, no se usa salvo true.
        'busqueda_web_sodimac' => filter_var(env('COTIZ_GEMINI_BUSQUEDA_WEB_SODIMAC', false), FILTER_VALIDATE_BOOL),
        // Modelo preferido para la búsqueda web: gemini-3.8-flash con google_search responde sin contenido.
        'modelo_web' => trim((string) env('COTIZ_GEMINI_MODELO_WEB', 'gemini-3.7-flash')),
        // Vacío = el del modelo. Con «low» el modelo no busca en Google e inventa URLs.
        'thinking_web' => trim((string) env('COTIZ_GEMINI_THINKING_WEB', '')),
        // Tope de líneas por cotización; se buscan en tandas de lote_web (una llamada pagada por tanda).
        'max_lineas_web' => max(0, min(200, (int) env('COTIZ_GEMINI_MAX_LINEAS_WEB', 50))),
        'lote_web' => max(1, min(20, (int) env('COTIZ_GEMINI_LOTE_WEB', 10))),
        'max_adjuntos' => max(1, min(10, (int) env('COTIZ_GEMINI_MAX_ADJUNTOS', 4))),
        // Oportunidades: si MP no responde y el parser no lee el adjunto, Gemini extrae los productos.
        'rescate_adjunto' => filter_var(env('COTIZ_GEMINI_RESCATE_ADJUNTO', true), FILTER_VALIDATE_BOOL),
        'max_adjunto_mb' => max(1, min(14, (int) env('COTIZ_GEMINI_MAX_ADJUNTO_MB', 14))),
        // Fotos del maestro que la IA revisa por cotización cuando el nombre no confirma un accesorio; 0 = no revisar.
        'max_fotos' => max(0, min(60, (int) env('COTIZ_GEMINI_MAX_FOTOS', 24))),
        // Tarifas para estimar el costo mostrado en «Cotizar con IA» (USD). Verificar en la lista de precios de Google.
        // Los tokens de pensamiento se cobran como salida; la búsqueda web se cobra por llamada con google_search.
        'precios' => [
            'entrada_usd_1m' => (float) env('COTIZ_GEMINI_PRECIO_ENTRADA_USD_1M', 0.30),
            'salida_usd_1m' => (float) env('COTIZ_GEMINI_PRECIO_SALIDA_USD_1M', 2.50),
            'busqueda_usd' => (float) env('COTIZ_GEMINI_PRECIO_BUSQUEDA_USD', 0.035),
            'usd_clp' => (float) env('COTIZ_USD_CLP', 950),
        ],
    ],

    // Pool de candidatos del maestro antes de equivalencias Gemini (solo código+nombre; no sube tokens de IA).
    'cotizar_ia' => [
        'candidatos_por_linea' => max(10, min(40, (int) env('COTIZ_COTIZAR_IA_CANDIDATOS_POR_LINEA', 20))),
        'candidatos_por_termino' => max(5, min(20, (int) env('COTIZ_COTIZAR_IA_CANDIDATOS_POR_TERMINO', 12))),
        'busqueda_max_terminos' => max(3, min(10, (int) env('COTIZ_COTIZAR_IA_BUSQUEDA_MAX_TERMINOS', 6))),
    ],

    // Búsqueda de publicaciones en Mercado Libre (API). Sodimac opcional vía Gemini (cotiz.gemini.busqueda_web_sodimac).
    'mercadolibre' => [
        'habilitado' => filter_var(env('MERCADOLIBRE_HABILITADO', true), FILTER_VALIDATE_BOOL),
        'client_id' => trim((string) (env('MERCADOLIBRE_CLIENTE_ID') ?: env('MERCADOLIBRE_CLIENT_ID', ''))),
        'client_secret' => trim((string) env('MERCADOLIBRE_CLIENT_SECRET', '')),
        'refresh_token' => trim((string) env('MERCADOLIBRE_REFRESH_TOKEN', '')),
        'redirect_uri' => trim((string) env('MERCADOLIBRE_REDIRECT_URI', '')),
        'site_id' => trim((string) env('MERCADOLIBRE_SITE_ID', 'MLC')) ?: 'MLC',
        'timeout' => max(5, min(60, (int) env('MERCADOLIBRE_TIMEOUT', 20))),
        // Fotos de referencia en R2 ({prefijo}/MERCADOLIBRE/AAAA/MM/); se borran los meses más antiguos.
        'imagenes_meses' => max(1, (int) env('MERCADOLIBRE_IMAGENES_MESES', 6)),
    ],

    // Estado de stock en Prisa (búsqueda pública por código = prod_item) para «Cotizar con IA».
    'prisa' => [
        'habilitado' => (bool) env('COTIZ_PRISA_STOCK', true),
        // Líneas sin vínculo al maestro: buscar en prisa.cl por descripción antes de Mercado Libre.
        'busqueda_texto' => (bool) env('COTIZ_PRISA_BUSQUEDA_TEXTO', true),
        'busqueda_texto_max_lineas' => max(0, min(120, (int) env('COTIZ_PRISA_BUSQUEDA_TEXTO_MAX_LINEAS', 40))),
        'busqueda_texto_max_resultados' => max(1, min(40, (int) env('COTIZ_PRISA_BUSQUEDA_TEXTO_MAX_RESULTADOS', 20))),
        'busqueda_texto_max_caracteres' => max(10, min(200, (int) env('COTIZ_PRISA_BUSQUEDA_TEXTO_MAX_CARACTERES', 120))),
        'busqueda_max_terminos' => max(4, min(12, (int) env('COTIZ_PRISA_BUSQUEDA_MAX_TERMINOS', 8))),
        // Sin maeprod: cotizar con precio/URL públicos de Prisa (referencia web) antes de Mercado Libre.
        'referencia_sin_maestro' => (bool) env('COTIZ_PRISA_REFERENCIA_SIN_MAESTRO', true),
        // Solo esquema + dominio: una URL con ruta (ej. la del login) no cambia dónde se busca.
        'base_url' => (static function (string $url): string {
            $partes = parse_url($url);

            return isset($partes['scheme'], $partes['host'])
                ? $partes['scheme'].'://'.$partes['host'].(isset($partes['port']) ? ':'.$partes['port'] : '')
                : 'https://www.prisa.cl';
        })((string) env('COTIZ_PRISA_URL', 'https://www.prisa.cl')),
        'cache_horas' => max(0, min(24, (int) env('COTIZ_PRISA_CACHE_HORAS', 3))),
        'timeout' => max(5, min(60, (int) env('COTIZ_PRISA_TIMEOUT', 15))),
        'concurrencia' => max(1, min(10, (int) env('COTIZ_PRISA_CONCURRENCIA', 5))),
        'max_codigos' => max(1, min(400, (int) env('COTIZ_PRISA_MAX_CODIGOS', 200))),
    ],

    // Sidecar PaddleOCR (tablas escaneadas producto/cantidad). En Docker: http://paddleocr:8080
    'paddleocr' => [
        'enabled' => filter_var(env('COTIZ_PADDLEOCR_ENABLED', true), FILTER_VALIDATE_BOOL),
        'url' => rtrim((string) env('COTIZ_PADDLEOCR_URL', 'http://127.0.0.1:8010'), '/'),
        'timeout' => max(30, min(600, (int) env('COTIZ_PADDLEOCR_TIMEOUT', 300))),
        'max_pages' => max(1, min(30, (int) env('COTIZ_PADDLEOCR_MAX_PAGES', 30))),
        // PDFs con ≥ N páginas van directo a extracción por hoja (más rápido que documento completo).
        'per_page_min_pages' => max(2, min(30, (int) env('COTIZ_PADDLEOCR_PER_PAGE_MIN', 6))),
        // Requests Paddle concurrentes por lote (2 evita saturar el sidecar; reintento secuencial cubre faltantes).
        'parallel_pages' => max(1, min(8, (int) env('COTIZ_PADDLEOCR_PARALLEL_PAGES', 2))),
    ],

    // Sidecar LibreOffice (vista previa Office → PDF). En Docker: http://libreoffice:8080
    'libreoffice' => [
        'enabled' => filter_var(env('COTIZ_LIBREOFFICE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'url' => rtrim((string) env('COTIZ_LIBREOFFICE_URL', 'http://libreoffice:8080'), '/'),
        'timeout' => max(30, min(180, (int) env('COTIZ_LIBREOFFICE_TIMEOUT', 120))),
    ],

    // Render free: evita spin-down (idle ~15 min) mientras hay jobs.
    // Solo activo con RENDER_KEEPALIVE=true (ver .env.render.example).
    // - Servidor: worker hace GET APP_URL/up (refuerzo; poco fiable solo).
    // - Browser: pantallas con proceso largo hacen Image+fetch+iframe a /up (patrón wake Reicol).
    'render_keepalive' => [
        'enabled' => filter_var(env('RENDER_KEEPALIVE', false), FILTER_VALIDATE_BOOL),
        // Debe ser < 15 (idle de Render free). Default 10.
        'minutes' => max(5, min(14, (int) env('RENDER_KEEPALIVE_MINUTES', 10))),
        // Intervalo del keep-alive desde el browser (ms) mientras hay proceso en curso.
        'browser_interval_ms' => max(15000, min(120000, (int) env('RENDER_KEEPALIVE_BROWSER_INTERVAL_MS', 60000))),
    ],

    'agile' => [
        'user' => env('COTIZ_AGILE_USER', 'AGI2025'),
        'password' => env('COTIZ_AGILE_PASSWORD', 'Rsdfh_jghagi'),
        'sistema' => env('COTIZ_AGILE_SISTEMA', 'API'),
        'maeprod_factor_precio_venta' => (float) env('COTIZ_AGILE_MAEPROD_FACTOR', 1.22),
        // Score mínimo para auto-vincular desde agilemaeprod por similitud de descripción.
        // Tras filtro de tokens distintivos; 20000 evita matches solo por PACK/COLORES/SURTIDOS.
        'vinculo_score_minimo' => (float) env('COTIZ_AGILE_VINCULO_SCORE_MINIMO', 20000),
    ],

    'mercadopublico' => [
        'base_url' => env('MERCADOPUBLICO_BASE_URL', 'https://api2.mercadopublico.cl'),
        'oc_v1_base_url' => env('MERCADOPUBLICO_OC_V1_BASE_URL', 'https://api.mercadopublico.cl/servicios/v1/publico'),
        'ticket' => env('MERCADOPUBLICO_TICKET', ''),
        // Código proveedor MP (CodigoProveedor) para listar OC v1 por fecha — clave RUT normalizado.
        'codigo_proveedor_por_rut' => [
            '76185139K' => env('MERCADOPUBLICO_CODIGO_PROVEEDOR_ROMULO', '1276139'),
            '763568555' => env('MERCADOPUBLICO_CODIGO_PROVEEDOR_REICOL', '1417881'),
        ],
        // Ventana corta (desde fecha cierre/último cambio −1) donde se permite match por nombre/prefijo/monto.
        'oc_busqueda_max_dias' => max(4, min(31, (int) env('MERCADOPUBLICO_OC_BUSQUEDA_MAX_DIAS', 31))),
        // El listado OC v1 por fecha ubica cada OC en el día de su estado actual (enviada, aceptada,
        // recepción conforme…), no en su creación: se busca por COT desde la adjudicación hasta hoy.
        'oc_busqueda_max_dias_atras' => max(7, min(366, (int) env('MERCADOPUBLICO_OC_BUSQUEDA_MAX_DIAS_ATRAS', 180))),
        // Llamadas HTTP (sin caché) por resolución; lo no revisado se retoma en la próxima consulta.
        'oc_busqueda_max_llamadas' => max(1, min(400, (int) env('MERCADOPUBLICO_OC_BUSQUEDA_MAX_LLAMADAS', 40))),
        // Listado sin CodigoProveedor (pesado): solo en los N días más recientes si hay código proveedor.
        'oc_busqueda_dias_sin_proveedor' => max(0, min(31, (int) env('MERCADOPUBLICO_OC_BUSQUEDA_DIAS_SIN_PROVEEDOR', 2))),
        // Caché de listados por proveedor de días cerrados (anteayer o antes); 0 = sin caché.
        'oc_listado_cache_dias' => max(0, min(120, (int) env('MERCADOPUBLICO_OC_LISTADO_CACHE_DIAS', 30))),
        // Días desde la OC emitida (fecha_ultimo_cambio) buscando el código AG; luego «Código OC no encontrado».
        'oc_codigo_plazo_dias' => max(7, min(366, (int) env('MERCADOPUBLICO_OC_CODIGO_PLAZO_DIAS', 60))),
        // Backfill ocompra: ventana ±N días alrededor de fecha_ultimo_cambio (ahorra cuota).
        'oc_backfill_radio_dias' => max(0, min(7, (int) env('MERCADOPUBLICO_OC_BACKFILL_RADIO_DIAS', 3))),
        'regiones' => array_values(array_filter(array_map(
            'intval',
            array_map('trim', explode(',', (string) env(
                'MERCADOPUBLICO_REGIONES',
                // Sin Magallanes (12). Isla de Pascua se excluye por comuna en código.
                '1,2,3,4,5,6,7,8,9,10,11,13,14,15,16',
            ))),
        ))),
        'analisis_admin_habilitado' => filter_var(env('MERCADOPUBLICO_ANALISIS_ADMIN', false), FILTER_VALIDATE_BOOL),
        // Legado: ya no se usa. Ver Oportunidades = todos los ejecutivos + superadmin (User::canVerOportunidades).
        'oportunidades_viewers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MERCADOPUBLICO_OPORTUNIDADES_VIEWERS', '')),
        ))),
        // Primer día histórico para la búsqueda automática de oportunidades.
        // Si quedan días sin corrida completed, se procesan desde esta fecha hasta hoy.
        'fecha_inicio_busqueda' => env('MERCADOPUBLICO_FECHA_INICIO_BUSQUEDA', '2026-07-14'),
        'sync_dias' => max(1, (int) env('MERCADOPUBLICO_SYNC_DIAS', 30)),
        'sync_dias_inicial' => max(1, (int) env('MERCADOPUBLICO_SYNC_DIAS_INICIAL', 180)),
        'sync_max_detalle' => (int) env('MERCADOPUBLICO_SYNC_MAX_DETALLE', 50),
        'detalle_cache_segundos' => max(60, (int) env('MERCADOPUBLICO_DETALLE_CACHE_SEGUNDOS', 3600)),
        // Timeout HTTP por request. LOW_SPEED_LIMIT=0 desactiva el corte por velocidad baja (cURL).
        'api_timeout_segundos' => max(15, min(180, (int) env('MERCADOPUBLICO_API_TIMEOUT_SEG', 45))),
        'api_connect_timeout_segundos' => max(5, min(60, (int) env('MERCADOPUBLICO_API_CONNECT_TIMEOUT_SEG', 15))),
        'api_low_speed_time_segundos' => max(0, min(120, (int) env('MERCADOPUBLICO_API_LOW_SPEED_TIME_SEG', 20))),
        'api_low_speed_limit_bytes' => max(0, (int) env('MERCADOPUBLICO_API_LOW_SPEED_LIMIT_BYTES', 10)),
        'api_reintentos_http' => max(1, (int) env('MERCADOPUBLICO_API_REINTENTOS', 3)),
        'api_espera_reintento_seg' => max(1, (int) env('MERCADOPUBLICO_API_ESPERA_REINTENTO_SEG', 5)),
        // Tras 504/timeout de una página: reintentar esa misma página (no al tiro) antes de saltar.
        'oportunidad_pagina_reintentos' => max(0, min(3, (int) env('MERCADOPUBLICO_PAGINA_REINTENTOS', 1))),
        'oportunidad_pagina_reintento_seg' => max(3, min(60, (int) env('MERCADOPUBLICO_PAGINA_REINTENTO_SEG', 8))),
        // Tope de seguridad. La búsqueda sigue mientras MP traiga página llena (50);
        // el piso 200 ignora un env viejo de 8/20 que cortaba Metropolitana.
        'oportunidad_max_paginas' => max(200, min(500, (int) env('MERCADOPUBLICO_OPORTUNIDAD_MAX_PAGINAS', 200))),
        // Si el título no trae la frase, abrir la ficha pública y buscar en los productos.
        'oportunidad_buscar_en_ficha' => filter_var(env('OPORTUNIDAD_BUSCAR_EN_FICHA', true), FILTER_VALIDATE_BOOL),
        'oportunidad_ficha_timeout_segundos' => max(3, min(20, (int) env('OPORTUNIDAD_FICHA_TIMEOUT_SEG', 8))),
        'oportunidad_ficha_presupuesto_segundos' => max(30, min(180, (int) env('OPORTUNIDAD_FICHA_PRESUPUESTO_SEG', 100))),
        // Segundos sin update_at para considerar la corrida colgada (worker caído o HTTP trabado).
        // Con 1 job = 1 página, 90s era agresivo y reencolaba mientras aún procesaba.
        'oportunidad_corrida_stalled_segundos' => max(60, (int) env('MERCADOPUBLICO_OPORTUNIDAD_STALLED_SEG', 180)),
        // Job reservado sin worker (típico tras deploy): retomar antes que updated_at de la corrida.
        'oportunidad_job_reservado_stalled_segundos' => max(
            15,
            (int) env('MERCADOPUBLICO_OPORTUNIDAD_JOB_RESERVADO_SEG', 45),
        ),
        'alerta_desvio_pct' => (float) env('MERCADOPUBLICO_ALERTA_DESVIO_PCT', 15),
        'resultados_admin_habilitado' => filter_var(env('MERCADOPUBLICO_RESULTADOS_ADMIN', true), FILTER_VALIDATE_BOOL),
        'resultados_delay_ms' => max(0, (int) env('MERCADOPUBLICO_RESULTADOS_DELAY_MS', 500)),
        // Pausa entre cotizaciones en la corrida de adjuntos (3.er proceso, tras sync al par).
        'adjuntos_delay_ms' => max(0, (int) env('MERCADOPUBLICO_ADJUNTOS_DELAY_MS', 500)),
        // Máx. consultas MP en vuelo (Http async). El siguiente se dispara sin esperar respuesta.
        'resultados_concurrencia' => max(1, (int) env('MERCADOPUBLICO_RESULTADOS_CONCURRENCIA', 5)),
        // Tope superior configurable (evita valores accidentales muy altos).
        'resultados_concurrencia_max' => max(1, (int) env('MERCADOPUBLICO_RESULTADOS_CONCURRENCIA_MAX', 200)),
        // Espera entre disparos sucesivos (no entre fin de lote). VPS: 5s (antes 20s).
        'resultados_stagger_ms' => max(0, (int) env('MERCADOPUBLICO_RESULTADOS_STAGGER_MS', 2000)),
        'resultados_nota_max_segundos' => max(60, (int) env('MERCADOPUBLICO_RESULTADOS_NOTA_MAX_SEG', 180)),
        'resultados_nota_alerta_segundos' => max(60, (int) env('MERCADOPUBLICO_RESULTADOS_NOTA_ALERTA_SEG', 180)),
        // Default 30 min (antes 43200 = 12 h dejaba corridas eternas al ~99%).
        'resultados_corrida_colgada_segundos' => max(300, (int) env('MERCADOPUBLICO_RESULTADOS_COLGADA_SEG', 1800)),
        // Consulta masiva automática («Consultar ahora») vía scheduler.
        'resultados_schedule_habilitado' => filter_var(env('MERCADOPUBLICO_RESULTADOS_SCHEDULE', true), FILTER_VALIDATE_BOOL),
        'resultados_schedule_hours' => env('MERCADOPUBLICO_RESULTADOS_SCHEDULE_HOURS', '10,19'),
        // Backfill periódico de notas.region (comisiones / listados).
        'regiones_backfill_schedule' => filter_var(env('MERCADOPUBLICO_REGIONES_BACKFILL_SCHEDULE', true), FILTER_VALIDATE_BOOL),
        'regiones_backfill_limit' => max(1, (int) env('MERCADOPUBLICO_REGIONES_BACKFILL_LIMIT', 25)),
        'regiones_backfill_delay_ms' => max(0, (int) env('MERCADOPUBLICO_REGIONES_BACKFILL_DELAY_MS', 1500)),
        // Catch-up al login: solo Render (el contenedor duerme). En VPS el scheduler dispara a la hora.
        // RENDER lo inyecta la plataforma; en Hetzner no existe → false.
        'resultados_catchup_login' => filter_var(
            env('MERCADOPUBLICO_RESULTADOS_CATCHUP_LOGIN', env('RENDER') ? 'true' : 'false'),
            FILTER_VALIDATE_BOOL,
        ),
        // No reconsultar en la corrida masiva (10/19) si ya se consultó hoy.
        // La siguiente corrida del mismo día las omite; vuelven al día siguiente.
        'resultados_skip_consultadas_mismo_dia' => filter_var(
            env('MERCADOPUBLICO_RESULTADOS_SKIP_MISMO_DIA', true),
            FILTER_VALIDATE_BOOL,
        ),
        // En masiva: primer horario de proceso ≥ fecha_ultimo_cambio (ej. 17:05 → slot 19).
        // Fallos (último detalle exito=false) entran en la corrida siguiente sin re-esperar el slot.
        'resultados_filtrar_por_ultimo_cambio' => filter_var(
            env('MERCADOPUBLICO_RESULTADOS_FILTRAR_ULTIMO_CAMBIO', true),
            FILTER_VALIDATE_BOOL,
        ),
        'adjuntos_disk' => env('R2_ADJUNTOS_DISK', 'r2_adjuntos'),
        'adjuntos_prefix' => env('R2_ADJUNTOS_PREFIX', ''),
        'compra_agil_adjuntos_base' => env(
            'MP_COMPRA_AGIL_ADJUNTOS_BASE',
            'https://servicios-compra-agil.mercadopublico.cl',
        ),
        // Clave pública del buscador (header user_key). Vacío = se obtiene del JS del portal.
        'compra_agil_user_key' => env('MP_COMPRA_AGIL_USER_KEY', ''),
        // Respaldo de detalle (vinculación / oportunidades) cuando api2 da 502/503/504, timeout o cuota.
        'detalle_respaldo_buscador' => filter_var(env('MP_DETALLE_RESPALDO_BUSCADOR', true), FILTER_VALIDATE_BOOL),
        // Vinculación interna: un solo intento a api2. Si se demora, queda tiempo para la ficha pública
        // antes del corte de 3 minutos del worker.
        'vinculo_api2_presupuesto_segundos' => max(12, min(40, (int) env('MP_VINCULO_API2_PRESUPUESTO_SEG', 20))),
        'buscador_api_base' => env('MP_BUSCADOR_API_BASE', 'https://api.buscador.mercadopublico.cl'),
        // Clave pública (header x-api-key) del JS de buscador.mercadopublico.cl; si MP la rota, actualizar aquí.
        'buscador_api_key' => env('MP_BUSCADOR_API_KEY', 'e93089e4-437c-4723-b343-4fa20045e3bc'),
        'buscador_api_timeout_segundos' => max(10, min(60, (int) env('MP_BUSCADOR_API_TIMEOUT_SEG', 35))),
        'http_without_verifying' => filter_var(env('MP_HTTP_WITHOUT_VERIFYING', false), FILTER_VALIDATE_BOOL),
    ],
];
