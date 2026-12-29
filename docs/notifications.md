# Bandeja de notificaciones (`/notificaciones`)

Las notificaciones (`UserNotification`) se **generan una por evento**: los envíos
de `UserNotificationManager` no cambian (un `document_imported` por documento
analizado, un `status_changed` por fila de `StatusHistory`, un
`agent_document_downloaded` por lote del agente, etc.). El badge
(`countUnreadByUser`, `NotificationBell`, `UserMenu`), el resumen de actividad y
`RecentNotifications` siguen contando y listando **eventos**.

Solo la bandeja `/notificaciones` las **agrupa en lectura**. No hay migración ni
campo nuevo: la agrupación se calcula en cada petición sobre las filas
existentes.

## Piezas

| Pieza | Papel |
|---|---|
| `UserNotificationRepository::findAllForInbox()` | Todas las notificaciones del usuario (o de un tipo), en orden cronológico, con la solicitud en la misma consulta (sin N+1). |
| `App\Service\Notification\NotificationGrouper` | Agrupación y fusión. PHP puro, se prueba sin Doctrine ni Twig. |
| `NotificationGroup` / `AgentBatch` | Modelo de lectura de una tarjeta y de un lote del agente fusionado. |
| `NotificationInbox` | Página de grupos (20 por página), totales y etiquetas de tipo (`TYPE_LABELS`, las de las píldoras). |
| `templates/notifications/_item.html.twig` | La fila de siempre (una notificación). |
| `templates/notifications/_group.html.twig` | Tarjeta plegable (`<details>`/`<summary>`, accesible con teclado). |

## Reglas

1. **Clave:** misma solicitud y ventana **encadenada** de 1 h
   (`NotificationGrouper::WINDOW_SECONDS = 3600`). Una notificación se une al
   último grupo de su solicitud si llega ≤ 1 h después del miembro anterior; si
   no, abre un grupo nuevo. Las ráfagas reales duran minutos: aviso del agente
   e importación del mismo fichero con ~50 s de diferencia; lote de 3 a las
   13:04 con importaciones a las 13:05. Una hora cubre de sobra una cola de
   análisis lenta y mantiene separada la actividad no relacionada. Se descartó
   la ventana por día natural: uniría un envío por la mañana con una respuesta
   por la tarde y partiría en dos una ráfaga que cruce la medianoche.
2. **Sin solicitud** (`access_request` NULL): un grupo por notificación, nunca se fusionan.
3. **Resumen** (grupos de más de una notificación): título de la solicitud,
   rango de fechas, «N eventos» (más «(M avisos)» si la fusión los reduce),
   conteo por tipo con la etiqueta de la píldora, transición de estado
   `fromStatus` del primer `status_changed`/`complaint_filed` → `toStatus` del
   último (macro `status_transition_pair`) e indicador «K sin leer».
4. **Detalle:** al desplegar, las filas individuales tal cual (mismo parcial,
   mismo enlace `/notificaciones/{id}/leer`), de la más reciente a la más antigua.
5. **Grupo de 1:** se pinta como la fila de siempre, sin tarjeta.
6. **Filtro por tipo** (`?type=`): se agrupa solo sobre ese tipo. El total y la
   paginación cuentan **grupos** («N grupos · M notificaciones»).
7. **Orden:** por el último evento del grupo, descendente.
8. **Fusión descarga del agente + importación:** un `agent_document_downloaded`
   y los `document_imported` **posteriores** del mismo grupo cuyo
   `metadata.filename` esté en sus `metadata.filenames[]`, dentro de 1 h desde
   el aviso del agente, son un solo lote lógico. En el resumen cuenta una vez
   (píldora «Documentación importada · 1» y la línea «N documentos importados
   por el agente · K analizados»); las importaciones fusionadas no suman en
   «Documentos importados». En el detalle se ven las dos filas y la de
   importación lleva la marca «analizado». Cada nombre de fichero se empareja
   una sola vez; si falta una importación (análisis pendiente o fallido), el
   lote vale con las que haya. **Solo sin filtro:** con un filtro de un tipo
   falta una de las dos partes y no se fusiona.

Leer una notificación individual y «Marcar todas como leídas» funcionan igual que antes.

## Coste

Cada página carga todas las notificaciones del usuario (o del tipo filtrado),
porque el corte entre páginas depende de la regla de ventana y no se puede
expresar en SQL. El usuario con más notificaciones en producción tiene unas
1 400 filas (consulta indexada por `user_id, created_at`). Si crece un orden de
magnitud, conviene acotar por fecha o materializar los grupos; eso requeriría
una nueva decisión, porque hoy la regla es solo lectura.
