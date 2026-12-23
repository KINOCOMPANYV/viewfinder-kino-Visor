# KINO · Plan de unificación (v1.1)

**Versión 1.1 · 21 dic 2026 · Aprobada en su forma simplificada por el dueño.**
Reemplaza la v1.0 (PR #276). Documento de avance **compartido entre Claude y Codex**: quien termine un trabajo de este plan actualiza la sección «Registro» en el mismo PR.

## 1. Regla central

- **La Hoja master manda siempre** en existencias.
- **Solo el visor de producción (main)** escribe la Hoja master y publica a los canales (catálogo, Shopify, Google Fotos).
- **SYS y KYTE alimentan la Hoja master a través del visor**: primero se compara (vista previa), luego se aprueba, se escribe y se relee para confirmar.
- **KYTE actualiza stock; sus precios solo se comparan** (no escribe precio).
- **Fase 1: ninguna carga cambia precios** (tampoco SYS).
- Si SYS y KYTE traen stock distinto para la misma referencia, gana el **corte más reciente**. Si no se puede saber, la referencia queda **«Por revisar»** y no se toca.
- **V2** es la futura evolución modular de main. Mientras tanto no escribe en la Hoja master ni en Shopify reales.

```mermaid
flowchart LR
  S[SYS] --> V[Visor main · comparar y validar]
  K[KYTE · stock] --> V
  V --> M[Hoja master]
  M --> C[Visor main · releer y confirmar]
  C --> T[Catálogo y pedidos]
  C --> H[Shopify Poedagar]
  C --> F[Google Fotos]
```

## 2. Reglas permanentes

1. Una referencia agotada no agota a las demás variantes de su familia.
2. Inventario vacío **nunca** equivale a cero: queda «Por revisar».
3. Marcar «Facturado» en bodega **no** descuenta inventario mientras no exista conciliación con SYS.
4. Ninguna automatización sobrescribe un dato más reciente.
5. Repetir el mismo archivo no debe producir cambios nuevos.
6. Shopify Poedagar: reserva 3 unidades, precio PRICE × 2,8. La reserva no toca el inventario físico.
7. Antes de cada fase: respaldo, prueba en copia, criterio de aceptación y forma de volver atrás.

## 3. Cuatro fases

| Fase | Trabajo | Estado 21 dic | Sale cuando |
|---|---|---|---|
| 1 | Unificar reglas SYS, KYTE y Hoja master en el visor (comparar → aprobar → escribir → releer; vacío ≠ 0; corte más reciente) | Programada, con las dos auditorías de Codex corregidas (falta decidir el precio público); **falta probar contra Google real, fusionar y hacer la primera carga** | Una carga SYS y una KYTE en copia, repetidas, sin cambios dobles |
| 2 | Shopify en main: unir #251 (base) con lo útil de #252; reserva 3, ×2,8, vista previa | Fusionada (#278); falta piloto real contra Shopify (`docs/AUDITORIA_FASE2.md`) | Piloto con pocas variantes; Shopify releído coincide con la vista previa |
| 3 | Retirar escrituras alternativas: TABLASK #80 (Hoja master solo lectura) y V2 #250 (sin «Enviar a Shopify»). **Solo después de comprobar la fase 2.** | #279 y v2 #250 fusionados; TABLASK #80 abierto (`docs/AUDITORIA_FASE3.md`) | Un solo emisor por destino durante un día supervisado |
| 4 | Consolidar inventario «Master manda» (modo comparar; reemplaza #273) y automatizaciones | Fusionada (#280) en modo comparación; falta probar con datos reales (`docs/AUDITORIA_FASE4.md`) | Dos ciclos sin diferencias inexplicadas |

**Notas técnicas verificadas**
- Las migraciones se registran por **nombre de archivo** (`migrate.php`): `042_shopify_pushes.sql` no choca con `042_agotados.sql`. Igual se renumera al unir #251/#252 (no está aplicada).
- Fase 1: la carga es comparar → aplicar → releer la hoja → visor (`src/services/InventoryLoad.php`); STOCK vacío queda `NULL` (migración 043). Detalle en `docs/AUDITORIA_FASE1.md`.
- Hasta la fase 1, las cargas KYTE/SYS que Claude hace a mano en la Hoja master y Shopify siguen solo con OK del dueño y respaldo.

## 4. Para después

**Pendientes de la fase 1:** repetir en Railway PRUEBAS las correcciones de la cuarta auditoría (22 dic) · carga de precios SYS (hoy ninguna pantalla los actualiza) · deshacer filas creadas con «Crear».

Conciliación avanzada con el kárdex de SYS · varias tiendas a la vez (cupos) · colas complejas · automatizaciones que todavía no hacen falta.

## 5. Registro

| Fecha | Fase | Resultado | Evidencia | Siguiente |
|---|---|---|---|---|
| 19 dic | 0 | Respaldos de Railway, Hoja master y 63 pedidos. Restauración sin ensayar. | Railway + Drive | Ensayar restauración en copia |
| 21 dic | 0 | Corrección de mayúsculas: 6.983 leídos, 0 altas y 0 bajas falsas en 4 ciclos | PR #275 | Mantener como prueba de regresión |
| 21 dic | — | Plan simplificado a v1.1 (KYTE actualiza stock vía visor; 4 fases) | PR #277 | Aprobar fase 1 |
| 21 dic | 1 | Tercera auditoría: 3 casos corregidos | `docs/AUDITORIA_FASE1.md` | Prueba con copia real de Google y MySQL |
| 21 dic | 1 | Segunda auditoría: 5 casos nuevos corregidos; precio público SYS vs Master por decidir | `docs/AUDITORIA_FASE1.md` | Decisión de precio y última auditoría |
| 21 dic | 1 | Auditoría de Codex: 8 hallazgos corregidos, con pruebas de regresión | `docs/AUDITORIA_FASE1.md` | Probar con copia conectada a Google |
| 21 dic | 1 | Carga SYS/KYTE con vista previa, historial y reversión. Probada en base aislada y hoja simulada (copia). | PR #277 · `docs/AUDITORIA_FASE1.md` | Revisar, fusionar y probar una carga real |
| 22 dic | 2 | Shopify en main (une #251 y #252); probado solo en simulado | `docs/AUDITORIA_FASE2.md` | Codex revisa; luego piloto |
| 22 dic | 1 | Cuarta auditoría de Codex: reintento ambiguo y estados Hoja master / visor (probado en simulado) | PR #277 · `15f1e41` | Codex audita |
| 22 dic | 4 | Comparación solo lectura y relectura de la hoja antes de Google Fotos; probado en simulado | `docs/AUDITORIA_FASE4.md` | Codex revisa; luego 2 ciclos reales |

Plantilla de fila: fecha · fase · PR · qué se cargó (SYS/KYTE, corte) · SKU confirmados / bloqueados · prueba y evidencia · seguir o revertir.
| 22 dic | 3 | TablasK y V2 sin escrituras; duplicados identificados | TABLASK #80 · #250 · `docs/AUDITORIA_FASE3.md` | Revisión de Codex |
