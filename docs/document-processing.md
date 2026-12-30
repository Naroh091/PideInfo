# Procesamiento de documentos

Cómo los documentos subidos son analizados por IA y enlazados automáticamente a las solicitudes de acceso.

## Flujo de subida

![Flujo de procesamiento de documentos](diagrams/png/document-upload-flow.drawio.png)

*Fuente editable: [`diagrams/document-upload-flow.drawio`](diagrams/document-upload-flow.drawio)*

El paso de embeddings es "dispara y olvida" desde el punto de vista de los handlers de documentos: los fallos no revierten la persistencia del documento. Los embeddings precomputados son consumidos de forma perezosa por `SuccessAnalyzer` y `ComplaintGenerator` a través de `DocumentEmbeddingsRetriever::loadVectorsForRequest()`; cuando aún no hay vectores almacenados (subida reciente, cola pendiente, sin texto extraído) ambos servicios recurren a la ruta inline de consulta basada en cadenas (`buildContextQuery`), por lo que la corrección se mantiene durante el intervalo.

Para hacer un backfill de embeddings de documentos existentes (tras el despliegue, o tras un borrado del corpus):

```bash
php bin/console app:documents:backfill-embeddings [--limit N] [--source upload|email|portal] [--type Response] [--force] [--sync] [--dry-run]
```

Por defecto, el comando despacha `GenerateDocumentEmbeddingsMessage` al transporte `analysis` (los workers lo procesan de forma asíncrona). `--sync` ejecuta el handler en línea, `--force` vuelve a generar embeddings de documentos que ya tienen filas, y `--dry-run` informa sin hacer nada.

La deduplicación basada en hash es uniforme en todas las rutas de ingesta: subida manual (`DocumentController::upload`), webhook del agente (`AgentWebhookProcessor`) y email entrante (`InboundEmailController`). Todas se basan en `(uploadedBy, contentHash)`, por lo que el mismo archivo subido a través de cualquier combinación de canales acaba como un único `Document`.

## Tipos de archivo soportados

| Formato | Tipos MIME |
|--------|-----------|
| PDF | `application/pdf` |
| Word | `application/vnd.openxmlformats-officedocument.wordprocessingml.document` (.docx), `application/msword` (.doc) — se extrae el texto (`WordTextExtractor`: PhpWord para .docx, `antiword` para .doc) y se envía como texto al modelo |
| Texto | `text/plain` (.txt) — se envía inline como texto |
| Imágenes | `image/jpeg`, `image/png`, `image/gif` |
| ZIP | `application/zip` (el contenido se extrae y procesa individualmente) |

Tamaño máximo de **subida**: 50 MB. Tamaño máximo para **análisis con IA**: 14 MB (`DocumentAnalyzer::MAX_FILE_SIZE`); los ficheros entre 14 y 50 MB se almacenan pero el análisis falla con un error registrado en `processingError`.

## Análisis con IA 

### Análisis agéntico (AgenticDocumentAnalyzer)

`src/Service/AI/DocumentAgent/AgenticDocumentAnalyzer.php`

El análisis es **agéntico**: un loop de tool-calling (mismo patrón que `AgentChatOrchestrator`, sobre `CustomModelClient::chatWithTools`) que **siempre recibe el inventario del expediente** (tipos, fechas, orígenes y resúmenes de los documentos ya registrados, vía `CaseDocumentInventoryBuilder`) y termina con una llamada final con structured output (`DocumentAnalysisSchema`, `maxOutputTokens` 20k). El orden del handler es **pre-match → análisis → post-match**: antes de analizar se intenta resolver el expediente (documento ya enlazado o `sourceMetadata.expedienteRef`), de modo que el agente analice con contexto; si sigue huérfano, el post-match aplica la jerarquía de «Emparejamiento con solicitudes (Match)»: referencia normalizada → `matchedRequestId` → contenido.

Tools disponibles (en `src/Service/AI/DocumentAgent/Tool/`, autorizadas por `AnalysisToolContext` porque los workers de Messenger no tienen token de Security — las tools nunca aceptan IDs de usuario del modelo):

| Tool | Uso |
|------|-----|
| `list_case_documents` | Refresca el inventario del expediente |
| `read_case_document(documentId)` | Texto completo de otro documento del expediente (validado: mismo expediente y dueño) |
| `read_document_pages(first, last)` | Texto por páginas del documento en análisis (≤10 págs/llamada) — para expedientes compuestos |
| `search_user_requests(reference?, query?)` | Solicitudes registradas del dueño (organismo, fecha, expediente, referencias alternativas, referencia de reclamación, materia) para el matching agéntico de huérfanos; `reference` se compara normalizada (`ReferenceResolver`); el agente devuelve `matchedRequestId` |

Novedades del análisis frente al one-shot:

- **`origin`** (ciudadano / administracion / organismo_transparencia / organismo_judicial / otro): quién emite el documento. Solo se persiste en `aiMetadata`. Cross-check en `DocumentAnalysisNormalizer`: `alegaciones` + origen ciudadano ⇒ `respuesta_alegaciones`.
- **`phase`** (solicitud / reclamacion / judicial), validada contra el tipo (el tipo gana).
- **Justificantes REG**: `isRegistrationReceipt` + inventario ⇒ si el expediente ya tiene una solicitud, un justificante que la contiene se clasifica `acuse_recibo` (cinturón determinista en el normalizer con `hasRequestDocument`).
- **Expedientes compuestos**: `isComposite` + `subdocuments[{pages,type,description}]`; se clasifica por la pieza de mayor relevancia jurídica (p. ej. las alegaciones al final de un expediente completo del CTBG).
- **`publicBodyType`** (ayuntamiento / diputacion / consejeria_autonomica / ministerio / organismo_autonomo / universidad / otro): al crear el `PublicBody` se deriva su `level` (`AccessRequestMatcher::deriveLevel()`), en vez del antiguo `other` fijo.
- **`courtOutcome`** (estimatorio / desestimatorio / parcial / inadmision) para sentencias.

Prompts: `pideinfo-document-agent-analyze-system` / `-user` (`config/prompts/document/agent-analyze-*.md`). Trazas Langfuse: root `DocumentAnalysisAgent`, `doc-agent.tool-loop` por iteración, `doc-agent.tool.{name}` por ejecución de tool y `doc-agent.final`. Límites: 4 iteraciones de tools; si el modelo no llama a ninguna tool el resultado sigue siendo válido (inventario pre-inyectado + JSON por schema). Peor caso ~6 llamadas/documento — coincide con el burst del rate limiter `llm_api` (6 tokens, 1/s), que serializa sin fallar.

**Fallback one-shot.** Cualquier fallo del loop agéntico (error del backend, JSON inválido tras retries) recurre automáticamente a `DocumentAnalyzer` (una única llamada con los prompts `analyze-single`/`-multi`, sin contexto de expediente), con `warning` en logs. Ambos caminos comparten `DocumentPartsBuilder` (payloads), `ComplaintReceiptSniffer` (override determinista de acuses CTBG) y `DocumentAnalysisNormalizer` (normalización), así que el fallback también entiende los campos nuevos si el modelo los emite.

### Servicio DocumentAnalyzer (one-shot, fallback)

`src/Service/AI/DocumentAnalyzer.php`

El analizador lee el documento desde S3, lo codifica en base64 y lo envía a través de `LlmClient` al cliente compatible con OpenAI (`CustomModelClient`, modelo `CUSTOM_MODEL`) para un análisis rápido y rentable.

**Tratamiento de PDF en el backend personalizado.** Las APIs de chat compatibles con OpenAI solo aceptan imágenes vía `image_url`, por lo que los PDF no pueden reenviarse tal cual (el decodificador de imágenes upstream no consigue identificar los bytes). Cuando el documento es un PDF, `DocumentAnalyzer` intenta primero `PdfTextExtractor::extractFullTextFromContent` y decide qué payload enviar en función de si el texto extraído es utilizable:

- **PDFs con texto seleccionable** (la extracción devuelve al menos 200 caracteres y un ratio alfanumérico/no-espacio ≥ 0.5): se envía únicamente el texto extraído. Se omite la rasterización para mantener el payload pequeño.
- **PDFs escaneados o solo imagen** (extracción vacía, demasiado corta o mayoritariamente glifos basura): las primeras 30 páginas se rasterizan a PNG mediante `PdfRasterizer` (que ejecuta `pdftoppm` de `poppler-utils`) y se adjuntan como partes `image_url`, junto con cualquier texto parcial que haya salido del extractor.

La comprobación "¿es útil el texto extraído?" vive en `DocumentAnalyzer::isExtractedTextUseful()`. Las imágenes simples y los documentos `text/plain` no se ven afectados por esta rama.

**Documentos Word (.doc/.docx).** Tampoco pueden reenviarse como binario al backend OpenAI-compatible, así que `DocumentAnalyzer` extrae el texto con `WordTextExtractor` (PhpWord para .docx, `antiword` para .doc) y lo envía como una parte de texto. Si la extracción no devuelve texto, se envía solo el contexto. `text/plain` se inlinea directamente como texto.

### Fallback de OCR por visión en el pipeline de resoluciones

Muchas resoluciones de los órganos de transparencia (de forma notable las del **CTRM**, Región de Murcia) llegan como PDF **sin capa de texto en algunas o todas las páginas** (escaneos solo-imagen). El pipeline de ingesta de resoluciones aplica un *fallback* de OCR por visión, **global a todas las fuentes**, encapsulado en `App\Service\Document\PdfOcrTranscriber`:

1. `PdfTextExtractor::extractPageTexts()` devuelve el texto **por página** (sin el descarte de legibilidad de todo-o-nada que usa `extractPages()`), de modo que las páginas sin texto vienen como cadenas vacías y se pueden detectar individualmente.
2. Para cada página sin capa de texto utilizable (`pageNeedsOcr()`: menos de ~20 caracteres alfanuméricos), `PdfRasterizer::rasterizePageFromContent()` rasteriza **solo esa página** con `pdftoppm -f N -l N` a 200 DPI.
3. La imagen se envía al LLM multimodal vía `LlmClient::chat()` (partes `ContentPart::inlineData('image/png', …)`) para transcribirla literalmente; el texto transcrito se fusiona en la posición de su página.
4. **Ruta barata**: si todas las páginas ya tienen texto, no se rasteriza ni se llama al LLM (comportamiento idéntico al anterior para el 99% de los PDFs).

Se respeta un tope de páginas a transcribir por documento (`MAX_OCR_PAGES = 30`) para acotar el coste. El *fallback* se aplica por igual en la ruta **inline** (`ResolutionProcessingTrait::extractText()`) y en la **asíncrona** (`ProcessResolutionHandler::extractText()`), que delegan ambas en el mismo servicio para mantener la paridad.

**Forzar visión en TODAS las páginas (`--vision`):** además del *fallback* automático (que solo transcribe las páginas sin capa de texto), se puede forzar la transcripción por visión de **todas** las páginas pasando `forceVision = true` a `PdfOcrTranscriber::extractTextWithOcr()`. Esto ignora la capa de texto embebida (útil cuando `pdftotext` devuelve glifos mal mapeados). El flag está expuesto como `--vision` en:
- `app:resolutions:analyze --vision` (re-extracción de resoluciones ya cargadas; implica `--re-extract`).
- Todos los `app:*:load-resolutions --vision` (extracción en el momento de la carga), tanto inline como con `--async`. `$vision` se enhebra por `processInline()`/`downloadAndProcessPdf()`/`processMissingPdfs()` en la ruta inline y por `ProcessResolutionMessage::$forceVision` en la asíncrona. **No-op en fuentes Word** (CVAIP).

Las importaciones nocturnas programadas (`App\Schedule`) usan `--vision` para todas las fuentes basadas en PDF; CVAIP queda excluida por ser Word.

### Fecha de la resolución por visión (adjunto en el análisis)

La fecha de la resolución a menudo solo aparece en el **sello de firma electrónica** (repetido en cada pie de página), en un **margen lateral** o en el **título**, y la limpieza de texto (`cleanRawText`, dedup de líneas repetidas de `ResolutionAnalyzer::cleanText`) la elimina antes de que el LLM la vea. Un regex por fuente no escala a los 13 consejos, así que en lugar de re-extraer la fecha aparte, se le da contexto visual al **mismo** paso de análisis:

- `ResolutionAnalyzer::extractAnalysis()` / `analyze()` aceptan un parámetro opcional `?string $pdfBytes`. Cuando se proporciona (y no se omite la fecha), `ResolutionAnalyzer` rasteriza la **primera y la última página** con `PdfRasterizer::rasterizePageFromContent()` (200 DPI) y las adjunta como imágenes (`ContentPart::inlineData`) a la llamada `llm.chat` de la traza `resolution.extractAnalysis`. No hay llamada LLM adicional ni doble extracción.
- El prompt (`pideinfo-resolution-extract-analysis`, bloque `[resolution_date]`) instruye al modelo a **dar prioridad a las imágenes adjuntas** para la fecha (sello de firma, pie, margen, título), por encima del texto. El bloque vive en el prompt (Langfuse y el bundle `config/prompts/resolution/extract-analysis.md`), ya no se inyecta como variable.
- Quien pasa los bytes: la ruta inline de carga (`ResolutionProcessingTrait::analyzeResolution`), la asíncrona (`ProcessResolutionHandler::analyzeResolution`) y `AnalyzeResolutionsCommand` (rutas inline). Todos leen el PDF de `resolutions.storage` por `pdfStoragePath` (helper `readStoredPdfBytes`); devuelven `null` para fuentes Word, que siguen siendo solo-texto.
- **Coherencia:** `applyAnalysisResult()` descarta una fecha de resolución anterior a la `claimDate`/`infoRequestDate` (cronológicamente imposible) en vez de fijarla.

Así, re-analizar (`app:resolutions:analyze`) basta para rellenar/corregir la fecha por visión, sin un comando de fechas aparte.

**Estructura de la llamada a la API:**
- Backend: todas las llamadas (texto y visión) pasan por `LlmClient` → `CustomModelClient`, una API **compatible con OpenAI** configurada con `CUSTOM_MODEL` / `CUSTOM_MODEL_ENDPOINT` / `CUSTOM_MODEL_API_KEY`. Ya no hay ruta directa a Gemini para análisis/visión.
- Formato de respuesta: JSON vía `response_format` (`json_schema` cuando se pasa esquema, si no `json_object`).
- Temperatura: el backend **ignora la temperatura por petición** y aplica siempre `CUSTOM_MODEL_TEMP` (por defecto `1`).
- Timeout: 600 segundos (los documentos pueden ser grandes).

### Qué extrae la IA

El prompt instruye al modelo a devolver un objeto JSON con:

| Campo | Tipo | Descripción |
|-------|------|-------------|
| `documentType` | string | Uno de los tipos reconocidos (ver abajo) |
| `referenceNumber` | string | Número de expediente/referencia gubernamental |
| `publicBodyName` | string | Nombre del organismo público |
| `autonomousCommunityCode` | string | Código de CCAA (AND, AST, CAT, etc.) |
| `applicableLaw` | string | Nombre de la ley de transparencia aplicable |
| `documentDate` | string | Fecha del documento |
| `status` | string | Estado de la resolución extraído si aplica |
| `summary` | string | Resumen breve del contenido del documento |
| `requestTitle` | string | Título de la solicitud de acceso |
| `requestDescription` | string | Descripción de lo que se solicitó |
| `isExtension` | boolean | Si se trata de un aviso de ampliación de plazo |
| `newDeadlineDate` | string | Nuevo plazo explícito si se menciona |
| `extensionDays` | integer | Número de días de ampliación |
| `denialReason` | string | Motivo de la denegación |
| `isRedirection` | boolean | Si la solicitud fue redirigida |
| `redirectedToPublicBody` | string | Nombre del nuevo organismo público |
| `isThirdPartyRights` | boolean | Si se ven afectados derechos de terceros |
| `processingStartDate` | string | Fecha en que comenzó formalmente la tramitación |
| `alegationPoints` | array | Argumentos clave de las alegaciones de la administración |
| `keyPoints` | array | Puntos clave del documento (para respuestas, reclamaciones, resoluciones de reclamación y respuestas a alegaciones) |
| `hearing_days` | integer | Días para alegar cuando el documento abre un trámite de audiencia (`documentType = audiencia`) |
| `hearing_days_type` | string | Tipo de días del trámite de audiencia: `business` (hábiles) o `calendar` (naturales); por defecto `business` |
| `complianceDeadlineDate` | string | Solo `resolucion_reclamacion` estimatoria: fecha límite concreta (YYYY-MM-DD) que la resolución da a la administración para cumplir |
| `compliancePeriod` | integer | Solo `resolucion_reclamacion` estimatoria: nº de días/meses que la resolución da para cumplir |
| `compliancePeriodUnit` | string | Unidad de `compliancePeriod`: `business_days` (por defecto), `days` (naturales, solo si lo dice expresamente) o `months` |
| `origin` | string | Quién emite el documento: `ciudadano`, `administracion`, `organismo_transparencia`, `organismo_judicial`, `otro` |
| `phase` | string | Fase del procedimiento: `solicitud`, `reclamacion`, `judicial` (coherente con el tipo; el tipo gana) |
| `isRegistrationReceipt` | boolean | Si el PDF contiene un justificante de registro (REG/REGAGE) |
| `isComposite` | boolean | Si el PDF es un expediente compuesto por varias piezas |
| `subdocuments` | array | Piezas de un expediente compuesto: `{pages, type, description}` |
| `matchedRequestId` | string | UUID de la solicitud del usuario identificada por el agente (tool `search_user_requests`) |
| `complaintReference` | string | Solo documentos de fase de reclamación: referencia de la RECLAMACIÓN tal como aparece (`CTG 252/2026`, `888/2026 CTPD`); separada de `referenceNumber`. Nivel 1 del match y retroalimenta `complaint.externalId` |
| `courtOutcome` | string | Fallo de una sentencia: `estimatorio`, `desestimatorio`, `parcial`, `inadmision` |
| `publicBodyType` | string | Naturaleza del organismo: `ayuntamiento`, `diputacion`, `consejeria_autonomica`, `ministerio`, `organismo_autonomo`, `universidad`, `otro` — deriva `PublicBody.level` al crear el organismo |

**Trámite de audiencia.** Cuando `documentType = audiencia` y el análisis trae `hearing_days`, ambos
handlers (single y batch) delegan en `HearingProcessManager`, que crea de forma idempotente (clave: el
documento que lo dispara) un `HearingProcess` asociado a la reclamación: `startDate` = fecha del documento
y `endDate` calculada con `DeadlineCalculator::calculateHearingDeadline()` (el cómputo empieza el día
siguiente; en días hábiles salta fines de semana y festivos nacionales). También registra la entrada
correspondiente en `DeadlineHistory` (tipo `hearing`) y la nota del timeline incluye el plazo y la fecha
límite. El plazo se muestra en el dossier-notice del detalle (mientras está vivo), en la zona Plazos del
detalle (`RequestStatusSidebar`) y en la box de Plazos de la home (`DeadlineAlerts`).

### Clasificación de tipos de documento

La IA clasifica los documentos en estos tipos:

| Valor IA | Enum DocumentType | Etiqueta |
|----------|------------------|-------|
| `solicitud` | Request | Solicitud |
| `acuse_recibo` | Receipt | Acuse de recibo |
| `inicio_tramitacion` | ProcessingStart | Inicio de tramitación |
| `resolucion` | Response | Respuesta (denegada o concedida total) |
| `inadmitida` | Response | Respuesta — además fija posición `finished` + `resolutionResult = inadmitted` |
| `parcialmente_concedida` | Response | Respuesta — además fija posición `finished` + `resolutionResult = partially_granted` |
| `notificacion` | Notification | Notificación pura (sin contener decisión de fondo) |
| `prorroga` | Extension | Prórroga |
| `traslado` | Redirection | Traslado a otro órgano |
| `afectacion_terceros` | ThirdPartyRights | Afectación derechos terceros |
| `reclamacion` | Complaint | Reclamación |
| `acuse_recibo_reclamacion` | ComplaintReceipt | Acuse recibo reclamación |
| `inicio_tramitacion_reclamacion` | ComplaintProcessingStart | Inicio tramitación reclamación |
| `resolucion_ctbg` | ComplaintResolution | Resolución CTBG |
| `alegaciones` | Alegaciones | Alegaciones |
| `respuesta_alegaciones` | AlegationResponse | Respuesta a alegaciones |
| `subsanacion` | Subsanacion | Subsanación solicitada |
| `subsanacion_respuesta` | SubsanacionResponse | Subsanación presentada |
| `audiencia` | Audiencia | Trámite de audiencia |
| `ampliacion_reclamacion` | ComplaintExtension | Ampliación de reclamación |
| `comunicacion_consejo_administracion` | ComplaintInterAdmin | Comunicación Consejo–Administración (requerimiento de remisión de expediente, justificante REGAGE de la administración ante el Consejo…) — procedural, sin efectos de estado |
| `reiteracion_cumplimiento` | ComplianceReminder | Reiteración de cumplimiento — comunicación de oficio del Consejo al ciudadano: ha reiterado a la administración el cumplimiento de una resolución estimatoria vencido el plazo — procedural, sin efectos de estado |
| `recurso_contencioso` (`recurso_contencioso_administrativo`) | CourtAppeal | Recurso contencioso-administrativo — fija `courtStatus = in_court` |
| `sentencia` | CourtRuling | Sentencia judicial — `courtOutcome` estimatorio/parcial ⇒ `court_granted`; desestimatorio/inadmision ⇒ `court_denied`; sin fallo ⇒ solo timeline |
| `auto_judicial` (`auto`, `providencia`) | CourtOrder | Auto / providencia — solo timeline |
| `senalamiento` | CourtHearingNotice | Señalamiento de vista — solo timeline |
| `escrito_judicial` | CourtOther | Escrito judicial — solo timeline |

> Los labels `inadmitida` y `parcialmente_concedida` clasifican el sentido de la resolución (no son tipos de documento aparte). El normalizer en `DocumentAnalyzer::normalizeDocumentAnalysis` mapea ambos a `DocumentType::Response` y expone un `accessRequestStatus` extra que `ProcessDocumentHandler` aplica al `AccessRequest` (ver `AccessRequest::STATUS_INADMITTED` / `STATUS_PARTIALLY_GRANTED`).

### Análisis por lotes

Cuando se suben varios archivos juntos (por ejemplo, el contenido de un ZIP), `ProcessDocumentBatchHandler` los analiza **secuencialmente con el agente**, pasando a cada documento el contexto incremental del lote (`batchSiblings`: los anteriores ya clasificados con tipo y resumen, los pendientes por nombre). Es la clave del caso REG (justificante + solicitud en el mismo envío): al analizar el segundo documento, el primero ya consta como solicitud. En cuanto un análisis identifica el expediente (`matchedRequestId` o referencia), el resto del lote se analiza con el inventario real. Un documento fallido (p. ej. demasiado grande) no tumba el lote: se registra su `processingError` y se continúa. La llamada multi one-shot (`DocumentAnalyzer::analyzeMultiple()`) se conserva solo como fallback.

## Emparejamiento con solicitudes (Match)

El matching vive en `App\Service\Document\AccessRequestMatcher` y sus piezas de `App\Service\Document\Matching\`. Single y batch usan las mismas funciones: el single llama a `decide()`; el batch llama a `matchStrict()` por documento (resolución temprana del expediente) y a `matchSemantic()` sobre el análisis compartido. Antes del análisis sigue el **pre-match** sin IA: documento ya enlazado o `sourceMetadata.expedienteRef`, comparado ahora de forma normalizada.

La decisión (nivel, score, motivos, candidatos) se guarda en `Document.aiMetadata['matching']`. De ahí la leen los modales, que no recalculan nada.

| Nivel | Cuándo | `matchMethod` | Modal |
|---|---|---|---|
| 1 `reference` | Referencia normalizada **única**: primero `complaintReference`, `referenceNumber` y `expedienteRef`; después las extraídas del contenido | `reference` | No |
| 2 `agentic` | `matchedRequestId` del agente, propio y de fase compatible | `reference` | No |
| 3 `semantic` | Score de contenido ≥ `SEMANTIC_HIGH` (0,70) y ≥ `SEMANTIC_MARGIN` (0,15) por encima del segundo | `semantic` | No (score y motivos auditados) |
| 4a `suggested` | Mejor candidato en [`SEMANTIC_LOW` 0,35, 0,70) con margen | `keywords` (enlace provisional) | **Verificar asociaciones** con la propuesta arriba |
| 4b `ambiguous` | Varias solicitudes con la misma referencia, o empate de contenido (margen < 0,15) | — (sin enlace) | **Huérfano** con «Posibles coincidencias» arriba |
| 5 `none` | Nada ≥ 0,35 | — | Huérfano como hoy (o creación si es Request/Receipt) |

Un caso `ambiguous` **nunca** crea una solicitud nueva ni elige a ciegas. Un `matchedRequestId` de fase incompatible (por ejemplo, una resolución de reclamación propuesta para una solicitud sin reclamación) no enlaza: se baja al nivel de contenido con la señal «propuesta del agente».

`MATCH_KEYWORDS` conserva su valor `keywords` porque el JS (`matchMethod === 'keywords'`) y `findKeywordMatchedByUser` lo leen como «pendiente de confirmación». Desde este cambio también cubre las sugerencias de contenido; `confirm-match` lo pasa a `reference` como antes.

### 1. Referencia normalizada

`ReferenceNormalizer` (puro) hace equivalentes:
- `CTG 252_26` = `CTG 252/2026` = `ctg-252-2026` = `252/2026`. El organismo es opcional; si consta en los dos lados, debe coincidir.
- `888_2026 CTPD` = `888/2026 CTPD` = `CTPDA 888/2026`. Los alias son los de CLAUDE.md: CTPD/CTPDA, CTAR/CTA, CTCLM/CRT.
- `Reclamación nº 02112/2026` = `2112/2026`: se quitan las palabras de relleno y los ceros a la izquierda.
- `regage26E…` = `REGAGE26e…` y `2026-935306` = `2026/935306`: esqueleto alfanumérico.

`RES-2026/1987` y `RECL-2026/1407` son genéricos (año delante), no números de reclamación.

`ReferenceResolver` compara contra el índice de referencias del usuario: `externalId`, `alternativeReferences`, `complaint.externalId` y su historial `externalIds`. Es una sola consulta escalar y la comparación se hace en PHP. Sustituye a `findByExternalId()`, que tenía tres problemas: igualdad exacta, `setMaxResults(1)` sin orden, y un `CAST(alternativeReferences AS TEXT) LIKE` que nunca encuentra referencias con `/`, porque la columna `json` las guarda escapadas como `\/`. `findByExternalId()` sigue existiendo solo para el webhook del agente, que no se ha tocado.

`ReferenceExtractor` extrae referencias del contenido con regex. Lee el nombre de fichero, `summary`, `requestTitle`, `requestDescription`, `keyPoints` y los primeros 2.500 caracteres de `fullText`, porque el cuerpo de una resolución cita otras resoluciones. Extrae:
- REGAGE, AC… y «expediente nº X», siempre.
- Números de reclamación con garante (`CTG 252_26`, `888/2026 CTPD`, `Reclamación nº 2112/2026`), solo en documentos de fase de reclamación.

### Retroalimentación de la referencia de reclamación

Tras un enlace cierto (`reference`/`agentic`/`semantic`, documento ya enlazado, `confirm-match` o enlace manual), `AccessRequestMatcher::recordComplaintReference()` rellena `complaint.externalId` si está vacío. Toma la referencia de `complaintReference`, o en su defecto de un `referenceNumber` o una referencia extraída con forma «NNN/AAAA + garante». La guarda en forma canónica (`CTPD 888/2026`).

**Nunca pisa** una referencia distinta: devuelve `conflict` y lo registra en el log. Tampoco toca nada si la referencia es la de la propia solicitud. El resultado queda en `aiMetadata['matching']['complaintReference']` (`recorded|already_known|conflict|no_complaint`). Se ejecuta después de `DocumentEffectsApplier`, para que una reclamación recién creada pueda recibirla.

### 2. Agéntico

`search_user_requests` muestra ahora `otras referencias` y `reclamación` de cada solicitud. Su parámetro `reference` usa el mismo `ReferenceResolver`: si hay una coincidencia, la devuelve; si hay varias, las lista con la instrucción «no elijas sin otra señal».

El contexto de documento huérfano (código de `AgenticDocumentAnalyzer`) pide que se llame con `reference` = la referencia del documento antes de concluir. El listón para devolver `matchedRequestId` no baja: solo con una coincidencia clara.

### 3–4. Contenido (`RequestMatchScorer`)

Puntuación determinista sobre el análisis ya hecho, sin embeddings ni llamadas extra. El pool son las 500 solicitudes más recientes del usuario, con organismo, reclamación y garante cargados en una sola consulta.

| Señal | Peso |
|---|---|
| Organismo: tokens distintivos de `publicBodyName` contenidos en el organismo de la solicitud (se ignoran «ayuntamiento», «consejería»…) | 0,30 (completo) / 0,15 (≥ mitad) |
| Tema: solape de tokens de título, descripción, resumen y puntos clave frente a título y descripción de la solicitud (≥ 2 tokens) | 0,35 × solape |
| Fecha del documento ≥ `sentAt` | 0,10 |
| Documento de reclamación y solicitud con reclamación | 0,10 |
| Identificador clásico (contrato, NIF, código) en título o descripción (`extractKeywords`) | 0,20 |
| Mismo año o mismo garante de referencia: solo refuerzo, si organismo + tema ≥ 0,15 | 0,05 cada uno |
| Propuesta del agente rebajada | 0,10 |

Incompatibilidades (no enlaza nunca):
- Borrador sin enviar, para cualquier documento que no sea Request/Receipt.
- Documento de reclamación para una solicitud sin reclamación, salvo los que la abren (reclamación, acuse o inicio de tramitación), que pueden llegar antes de que exista la fila `complaint`.
- Documento fechado más de un día antes del envío (salvo Request/Receipt).

### Re-match de huérfanos

`app:rematch-orphaned-documents` ejecuta la misma jerarquía (`decide()`) sobre el análisis guardado, sin volver a llamar a la IA. Va en **dry-run por defecto** e informa del nivel alcanzado por cada documento.

Con `--apply`:
- Enlaza los niveles `reference`/`agentic`/`semantic` y retroalimenta la referencia de reclamación.
- Los `suggested` quedan como enlace provisional (`keywords`).
- Los `ambiguous`/`none` siguen huérfanos, con los candidatos guardados para el modal.

Opciones: `--user=<email>` y `--limit`. No aplica efectos de estado (igual que antes). `--dry-run` se acepta por compatibilidad.

### 3. Creación automática

Si el documento es una solicitud (`DocumentType::Request`) o un acuse de recibo (`DocumentType::Receipt`) y ninguna solicitud existente coincide, el handler crea una nueva `AccessRequest`:

1. Busca o crea el `PublicBody` a partir del nombre extraído por la IA
2. Determina la `ApplicableLaw` — primero por comunidad autónoma, luego por nombre de ley, recurriendo a la ley estatal como último recurso
3. Extrae la fecha de envío a partir de la fecha del documento
4. Crea la solicitud vía `AccessRequestManager::create()`

Método de emparejamiento registrado: `Document::MATCH_CREATED`

Si el tipo de documento es cualquier otro y no se encuentra coincidencia, el documento queda **huérfano** (sin solicitud de acceso enlazada). El usuario puede enlazarlo más tarde manualmente a través del modal "Importar documento sin asignar" en la página de detalle de cualquier solicitud.

## Actualizaciones de estado desde documentos

Una vez que un documento se enlaza a una solicitud, el handler actualiza la solicitud según el tipo de documento:

| Tipo de documento | Cambio de estado |
|---------------|-------------|
| Receipt | Status → `processing`, establece `acknowledgedAt` |
| Response | Status → `granted`/`denied` según el análisis de IA, establece `resolvedAt` |
| Extension | Amplía el plazo según el periodo legal, incrementa el contador de ampliaciones |
| ProcessingStart | Recalcula el plazo a partir de la fecha de inicio de tramitación |
| Redirection | Actualiza el organismo público, registra el original, establece `redirectedAt` |
| ThirdPartyRights | Suspende el plazo, establece periodo de alegaciones de 15 días |
| Complaint | Crea `AccessRequestComplaint`, establece plazo de 3 meses |
| ComplaintReceipt | Asegura que existe la reclamación, recalcula el plazo desde la fecha del acuse |
| ComplaintProcessingStart | Asegura que existe la reclamación, recalcula el plazo desde la fecha de tramitación |
| ComplaintResolution | Establece el estado de la reclamación a granted/denied/archived según el análisis de IA. Si se estima: la solicitud pasa a `granted` (Pendiente de recepción) y se fija `complianceDeadlineAt` con el plazo extraído de la resolución (`complianceDeadlineDate` o `compliancePeriod` + `compliancePeriodUnit`) o, si no consta, el defecto legal (ver docs/complaint-workflow.md) |
| Alegaciones | Asegura que existe la reclamación, extrae los puntos de alegación |
| Subsanacion | Asegura que existe la reclamación, registra entrada en el timeline |
| SubsanacionResponse | Asegura que existe la reclamación, registra entrada en el timeline |
| Audiencia | Asegura que existe la reclamación, registra entrada en el timeline |
| ComplaintExtension | Asegura que existe la reclamación, registra entrada en el timeline |
| ComplaintInterAdmin | Asegura que existe la reclamación; solo timeline (sin cambio de estado ni notificación) |
| ComplianceReminder | Asegura que existe la reclamación; solo timeline (sin cambio de estado, plazo ni notificación) |
| CourtAppeal | `courtStatus` → `in_court` vía `AccessRequestManager::changeStatus` |
| CourtRuling | `courtStatus` → `court_granted`/`court_denied` según `courtOutcome`; sin fallo, solo timeline |
| CourtOrder / CourtHearingNotice / CourtOther / Court | Solo timeline (`statusType = courtStatus`) |

Todos los cambios de estado crean entradas en `StatusHistory`. Los cambios de plazo crean entradas en `DeadlineHistory`. Los efectos viven en `App\Service\Document\DocumentEffectsApplier`, compartido por el handler single y el batch (paridad garantizada). En los tipos judiciales el `referenceNumber` extraído (nº de procedimiento) **no** escribe el `externalId` de la solicitud ni de la reclamación.

### Número de expediente (`externalId`)

El `referenceNumber` extraído se guarda como `externalId` de la entidad correspondiente:

- **Documentos de solicitud**: se escribe en `AccessRequest::externalId` solo si todavía está vacío (write-once); el expediente de la solicitud no cambia una vez asignado.
- **Documentos de reclamación** (`Complaint`, `ComplaintReceipt`, `ComplaintProcessingStart`, `ComplaintResolution`, `Alegaciones`, `AlegationResponse`, `Subsanacion`, `SubsanacionResponse`, `Audiencia`, `ComplaintExtension`): se escribe en `AccessRequestComplaint::externalId` y **siempre se actualiza al más reciente**. El CTBG asigna o reemplaza el número de expediente a lo largo de las fases (acuse → inicio de tramitación → resolución), por lo que se refleja siempre el último. `AccessRequestComplaint::setExternalId()` conserva los valores anteriores en `externalIds[]` para mantener el histórico.

## Reprocesamiento

Los documentos se pueden reprocesar haciendo clic en el botón de refrescar en la página de detalle de la solicitud. Esto despacha un nuevo `ProcessDocumentMessage` para el documento. El handler vuelve a ejecutar el análisis de IA y reaplica las actualizaciones de estado.

## Edición manual de documentos (renombrar / reclasificar)

Desde la lista de documentos de una solicitud, cada documento tiene un botón de lápiz que abre el modal "Editar documento" (`POST /documentos/{id}/editar`, `DocumentController::edit()`). Permite:

- **Renombrar**: fija `Document.customName`, un nombre visible que anula el derivado `"{TipoLabel} - {original}"`. Se guarda vacío ⇒ vuelve al nombre automático. Como `getDisplayFilename()` devuelve `customName` cuando está presente, el nombre elegido **sobrevive a un reprocesado** (el handler vuelve a llamar a `setOriginalFilename(getDisplayFilename())`).
- **Reclasificar / mover de fase**: cambia `Document.type`. La "fase" de un documento (solicitud / reclamación / judicial) **se deriva por completo de `DocumentType::isCourtRelated()` e `isComplaintRelated()`**, así que asignar un tipo de otra fase mueve el documento a la sección correcta (p. ej. corregir el resguardo de una reclamación mal clasificado como documento de la solicitud → `ComplaintReceipt`). El desplegable se construye desde el enum vía la extensión Twig `document_type_groups()` (agrupado en "Fase de solicitud" / "Fase de reclamación" / "Fase judicial"; `Unprocessed` no es asignable a mano).

El endpoint valida propiedad (`canAccessDocument()`) y token CSRF (`edit-document`). Es una **corrección de metadatos**: a diferencia de `link`, **no** reejecuta efectos de estado/plazo (evita duplicarlos). Si cambia el tipo y hay texto extraído, refresca los embeddings (`GenerateDocumentEmbeddingsMessage`). El tipo fijado a mano **persiste a un reprocesado posterior** porque `ProcessDocumentHandler` trata cualquier tipo distinto de `Unprocessed` como preasignado y lo prioriza sobre la IA (salvo el refinamiento Alegaciones/Complaint→Audiencia).

Tras guardar, la lista se refresca sin recargar la página volviendo a pedir el fragmento `app_solicitudes_documents_fragment`.

### Documentación de mero trámite (atenuada)

`DocumentType::isProcedural()` marca la documentación administrativa de bajo valor informativo — acuses de recibo (solicitud y reclamación), inicios de tramitación (solicitud y reclamación), prórrogas/ampliaciones, traslados a otro órgano, afectación a terceros y comunicaciones Consejo–Administración. En la lista de documentos estos se muestran con **menor peso visual** (clase `docs-row--muted`: nombre/icono atenuados) conservando su resumen y su posición, para no competir con la documentación básica de procedimiento (solicitudes, respuestas/resoluciones, reclamaciones, resoluciones de reclamación, alegaciones).

## Gestión de documentos huérfanos

Los documentos subidos sin estar enlazados a una solicitud (o que la IA no ha podido emparejar) están disponibles en el modal "Importar documento sin asignar".

Tras una subida, `orphanLinkModal` muestra primero la sección **«Posibles coincidencias»** (`#matchCandidates`): hasta 5 candidatos de `candidates[]`, ordenados por score, con porcentaje y motivos. Un clic enlaza con el mismo `POST /documentos/{id}/link`. Debajo siguen intactas las sugeridas por fecha u organismo, la búsqueda y la lista completa.

`keywordMatchModal` («Verificar asociaciones») muestra primero la **coincidencia propuesta** (`proposal`: el enlace provisional, con score y motivos). Confirmar y Rechazar funcionan como antes, y las «Otras posibles coincidencias» se enlazan con un clic.

Contrato JSON (`/documentos/status`, `/documentos/orphaned`; `/documentos/keyword-matched` añade `proposal`): `candidates[]` = `{requestId, title, externalId, complaintReference, publicBodyName, sentAt, status, statusLabel, url, score, reasons[]}`, ordenado por score. Las solicitudes de todos los candidatos se cargan en una consulta por petición, sin N+1. `status` añade `matchLevel` y `matchReasons`.

El modal de detalle de una solicitud muestra:
- Nombre y tipo del documento
- Fecha de subida
- Nombre del organismo público detectado
- Resumen de la IA

El usuario hace clic en "Enlazar" para enlazar un documento huérfano a la solicitud actual a través de `POST /documentos/{id}/link`.

Al enlazar manualmente, el documento aplica sus **efectos de estado completos** (mismo `DocumentEffectsApplier` que el pipeline automático) **solo si es el documento más actual**: si el expediente ya contiene otro documento con fecha posterior cuyo tipo también cambia el estado (`DocumentType::affectsState()`), se enlaza sin efectos para no pisar un estado más reciente (`DocumentEffectsApplier::isMostRecentStateChanging()`). Las fechas comparan por `documentDate` con fallback a `createdAt`.

## Procesamiento de email entrante

Los usuarios pueden recibir una dirección de email virtual (por ejemplo, `usuario-df49302da@pideinfo.es`) que proporcionan a las administraciones públicas. Los correos enviados a esta dirección se procesan automáticamente y sus adjuntos entran en el pipeline de documentos.

### Arquitectura

```
Email arrives at usuario-xxx@pideinfo.es
        │
        ▼
Cloudflare Email Routing (catch-all on pideinfo.es)
        │
        ▼
Cloudflare Email Worker (filters usuario-* prefix)
  ├── Parses MIME with postal-mime
  ├── Extracts body text + attachments
  └── POSTs JSON to /webhook/inbound-email
        │
        ▼
InboundEmailController
  ├── Validates X-Webhook-Secret header
  ├── Looks up user by virtual email address
  ├── Stores email body as .txt document in S3
  ├── Stores each attachment in S3
  ├── Creates Document entities (sourceType: 'email')
  └── Dispatches ProcessDocumentBatchMessage
        │
        ▼
Existing AI pipeline (same as manual uploads)
```

### Generación de email virtual

- Cada usuario puede generar una dirección de email virtual bajo demanda desde el dashboard
- Formato: `usuario-{token hex de 10 caracteres}@pideinfo.es`
- Generado por el servicio `VirtualEmailManager`
- Almacenado en `User.virtualEmail` (único, nullable)
- Solo los usuarios verificados pueden generar una dirección

### Tratamiento de documentos de email

- El cuerpo del email se almacena como documento `text/plain` y es analizado por el modelo para extraer números de referencia y contexto
- Los adjuntos se filtran por tipos MIME permitidos (PDF, imágenes, Word, texto)
- Todos los documentos del mismo email comparten un `emailGroupId` en su campo JSON `sourceMetadata`
- `Document.sourceType` se establece a `'email'` para distinguirlo de subidas manuales y de la sincronización del portal
- `Document.sourceMetadata` almacena: `{from, subject, date, emailGroupId, emailHash}` para emails, o metadatos específicos del portal para documentos sincronizados desde el portal
- `Document.contentHash` almacena el SHA-256 del contenido del archivo para deduplicación entre fuentes
- La detección de duplicados para emails utiliza un hash de `from + date + subject + número de adjuntos`
- Los documentos recibidos por email se pueden gestionar (descargar, vincular, eliminar, reprocesar) en la vista `/comunicaciones`, agrupados por `emailGroupId`; el resto de documentos del usuario se listan en `/documentos` (ver [inbound-email.md](inbound-email.md))

### Cloudflare Worker

Ubicado en `pideinfo-worker/`. Proyecto TypeScript desplegado con Wrangler:

```bash
cd pideinfo-worker
npm install
wrangler secret put WEBHOOK_SECRET
wrangler deploy
```

La `WEBHOOK_URL` se configura en las vars de `wrangler.jsonc`. `WEBHOOK_SECRET` debe establecerse como secret de Wrangler (no se commitea al código fuente).

### Seguridad

- Webhook autenticado mediante secret compartido (`INBOUND_EMAIL_WEBHOOK_SECRET`)
- Rate limit: 30 peticiones/minuto por IP
- Ruta excluida de la autenticación del firewall de Symfony (path `/webhook/`)
- Las direcciones desconocidas devuelven 200 silenciosamente (sin fuga de información)

## Gestión de errores

Si el análisis del modelo falla:
- El mensaje de error se almacena en `document.processingError`
- El documento se marca como no procesado
- El documento sigue accesible para clasificación manual
- El usuario puede reintentar mediante el botón de reprocesar

Si falla el emparejamiento con una solicitud:
- El documento se deja como huérfano
- No se aplica ningún cambio de estado
- El usuario puede enlazarlo manualmente más tarde
