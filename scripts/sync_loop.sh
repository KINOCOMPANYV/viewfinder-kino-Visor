#!/bin/bash
# Sincronización automática: hoja maestra y luego portadas (Drive + enlace foto ↔ producto).
# Corre al arrancar el contenedor (tras el deploy) y cada SYNC_INTERVAL_MINUTES (60 por defecto).
# AUTO_SYNC=0 en Railway la apaga. Los resultados salen en los logs del deploy.
[ "${AUTO_SYNC:-1}" = "0" ] && exit 0
cd /var/www/html || exit 0
sleep 20 # dejar que Apache arranque primero
# Búsqueda por foto: su propio ciclo cada 5 min (no espera la hora ni a la hoja/Drive). Prepara las portadas
# nuevas (la primera vez, todo el catálogo en varias vueltas); sin pendientes termina en un segundo.
( while true; do
    php scripts/cli_sync.php imagenes 2>&1 | cut -c1-2000
    php scripts/cli_sync.php agotados 2>&1 | cut -c1-500   # reintenta los agotados pendientes hacia Google Fotos (sin pendientes no hace nada)
    sleep 300
done ) &
# Revisión rápida: solo sincroniza si la hoja o Drive cambiaron (barata si no hay nada). SYNC_QUICK_MINUTES=0 la apaga.
# Si hay otra sync corriendo (candado vf_sync) se salta esa vuelta, así nunca se solapan.
if [ "${SYNC_QUICK_MINUTES:-10}" != "0" ]; then
    ( sleep 600
      while true; do
        php scripts/cli_sync.php rapido 2>&1 | cut -c1-1000
        sleep $(( ${SYNC_QUICK_MINUTES:-10} * 60 ))
      done ) &
fi
while true; do
    php migrate.php 2>&1 | grep -E "🆕|❌" | cut -c1-500  # reintenta la que no pudo correr al arrancar
    php scripts/cli_sync.php indice 2>&1 | cut -c1-500   # índice de búsqueda (rápido; antes de lo lento)
    php scripts/cli_sync.php carpetas 2>&1 | cut -c1-2000
    php scripts/cli_sync.php hoja 2>&1 | cut -c1-2000
    php scripts/cli_sync.php portadas 2>&1 | cut -c1-2000
    php scripts/cli_sync.php revision 2>&1 | cut -c1-2000 # 2 veces al día (REVISION_HORAS, 7 y 14 h Colombia): sync completa + revisión de errores
    php scripts/cli_sync.php comparar 2>&1 | head -20 | cut -c1-500  # solo lectura: Hoja master ↔ visor ↔ Google Fotos, 2 ciclos
    php scripts/cli_sync.php pedidos 2>&1 | cut -c1-500   # copia diaria de Pedidos bodega en Drive (de noche)
    php scripts/cli_sync.php respaldobd 2>&1 | cut -c1-500 # copia diaria de TODA la base MySQL (.sql.gz) en Drive (de madrugada)
    sleep $(( ${SYNC_INTERVAL_MINUTES:-60} * 60 ))
done
