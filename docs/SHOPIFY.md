# Shopify Poedagar (Admin → 🛍 Shopify)

Publica en la web Poedagar lo que dice la **Hoja master**. No escribe en la hoja ni en los productos del visor. No crea ni despublica productos.

## Reglas
- Código = SKU de la variante. Cada variante va sola.
- Existencias = máx(STOCK − `SHOPIFY_STOCK_RESERVE` (3), 0). STOCK negativo → 0.
- No se toca (se lista): STOCK vacío, ilegible o con fórmula; código repetido en la hoja o en varias variantes; código ambiguo, fuera de la hoja o sin SKU; variante sin control de inventario; código de una carga SYS/KYTE sin confirmar.
- Precio = PRICE × `SHOPIFY_PRICE_MULTIPLIER` (2,8), **solo si se marca la casilla al enviar**. PRICE vacío, 0 o raro: no se toca.

## Uso
1. Sube SYS/KYTE en 📦 Inventario y aplica.
2. «Generar vista previa» (no cambia nada). Para un piloto, escribe unos códigos.
3. Revisa, marca la confirmación y envía. Vale 1 hora y solo la más nueva. Antes de enviar se releen la Hoja master y Shopify (lo que cambió se omite con su motivo); después se relee Shopify.

## Errores y vuelta atrás
- Venta entre la vista previa y el envío: Shopify rechaza el lote de existencias (hasta 100) y no cambia nada de él. Genera otra vista previa.
- Caída o envío interrumpido: «Comprobar en Shopify» (solo lee) y luego una vista previa nueva, que solo trae lo que falta.
- «Revertir» devuelve el valor anterior solo donde Shopify aceptó este envío, aún conserva el valor enviado, ningún envío posterior lo tocó y nunca se le vio otro valor. Lo «sin respuesta» se revisa a mano.

## Variables (Railway)
`SHOPIFY_SHOP`, `SHOPIFY_CLIENT_ID` + `SHOPIFY_CLIENT_SECRET` (o `SHOPIFY_ACCESS_TOKEN`), permisos `read_products`, `write_products`, `read_inventory`, `write_inventory`, `read_locations`.
`SHOPIFY_ENVIO=1` habilita enviar y revertir (sin ella solo hay vista previa; no ponerla en copias de prueba con la tienda real).
Opcionales: `SHOPIFY_LOCATION_ID`, `SHOPIFY_STOCK_RESERVE`, `SHOPIFY_PRICE_MULTIPLIER`.
