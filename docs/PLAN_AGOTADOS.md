# Plan: Agotados visor ↔ Google Fotos (KINO CATÁLOGO CONTROL)

Estado: dueño aprobó **etapas 1 y 2, agotar directo** (2026-12-19); implementadas en el PR #271. Etapas 3 y 4 pendientes. Se trabaja en `main` (producción); v2 después.

## Qué hay hoy
- **Visor (este repo)**: Hoja master con STOCK, Pedidos bodega (alistar en celular), Admin.
- **KINO CATÁLOGO CONTROL** (repo `kino-catalogo-control`, Django): panel + robot que quita/pone fotos
  en los álbumes de Google Fotos por nombre de archivo. Ya tiene la entrada
  `POST /api/agotados/` con `Authorization: Bearer KINO_API_TOKEN` y cuerpo
  `{"agotados":[...], "disponibles":[...], "album":"opcional"}` (máx. 500 códigos). Nunca borra fotos.
- Falta: que el visor le hable, y que el visor sepa qué está agotado.

## Idea general (modular)
Una sola pieza en el visor hace de "cartero": `src/services/Agotados.php`.
Todos los botones (alistador, lista, admin) solo **anotan** el código en una tabla `agotados`;
el cartero los **envía** al panel de Google Fotos. Si el panel no responde, se reintenta solo
(en el sync, cada 10 min). Así ninguna pantalla espera a Google y no se pierde ningún aviso.

```
Alistador / Lista / Admin  →  tabla agotados (visor)  →  POST /api/agotados/  →  robot quita la foto
                                     ↑                                              │
                       badge «Agotado» en visor  ←  GET /api/agotados/lista  ←──────┘ (etapa 3)
```

## Etapas (un PR cada una)
1. **Conexión + Admin masivo**
   - Migración `agotados` (código, estado agotado/disponible, origen admin/alistador/lista, quién,
     pedido, enviado, respuesta, intentos, fechas).
   - `Agotados.php`: anotar, enviar en lotes de 500, reintentar. Variables Railway:
     `AGOTADOS_API_URL` y `AGOTADOS_API_TOKEN` (= `KINO_API_TOKEN` del panel). Sin ellas, solo anota.
   - Admin → «🚫 Agotados»: pegar códigos → previo (cuáles existen en el visor) → «Mandar agotados» /
     «Volver a disponible». Historial con respuesta del panel (retirados, no encontrados).
   - Paso `php scripts/cli_sync.php agotados` en el sync (reintentos).
2. **Alistador y listas**
   - Pedidos bodega: en cada producto, botón «🚫 Agotado» (pone 0 y lo anota con el nombre de quien alista).
   - Lista Bodega / pedido: marca en rojo los códigos con STOCK 0 en la Hoja master y botón
     «Mandar N agotados de esta lista» (confirma antes).
3. **Ver agotados en el visor**
   - Etiqueta «Agotado» en tarjeta, ficha y Pedidos bodega, leída de la tabla local (sin llamar en vivo).
   - Para ver también lo que se agota desde el panel de Google Fotos: añadir en `kino-catalogo-control`
     `GET /api/agotados/lista` (mismo token) y que el sync del visor la copie cada 10 min.
     (Requiere tocar ese repo.)
4. **(Opcional) Automático por stock**: Hoja master STOCK pasa a 0 → agotado; vuelve a >0 → disponible.
   Ojo: el panel ya puede leer el Excel de inventario; solo uno de los dos debe hacerlo.

## Seguridad
- Token solo en variables del servidor, nunca en el navegador ni en git. Comparación en tiempo constante (ya en el panel).
- Las pantallas públicas no mandan nada; solo Admin y quien pase `isBodegaAllowed()`.
- Todo queda registrado (quién, cuándo, qué respondió el panel). «Disponible» no salta bloqueos manuales del panel.

## Decisiones del dueño (pendientes)
1. ¿Alistador agota directo (recomendado; se puede deshacer) o queda «por confirmar» del Admin?
2. ¿Etapa 4 automática por stock, o solo manual por ahora (recomendado: manual primero)?
3. ¿Permiso para agregar el repo `kino-catalogo-control` a este proyecto (etapa 3)?
4. URL del panel en Railway y crear `KINO_API_TOKEN` (si no existe).
