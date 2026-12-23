# Typesense para Webuzo

[![Pruebas y release](https://github.com/ramplas/webuzo-typesense/actions/workflows/release.yml/badge.svg)](https://github.com/ramplas/webuzo-typesense/actions/workflows/release.yml)

[English](README.md)

Instala, actualiza, respalda y gestiona [Typesense](https://typesense.org) desde el panel de administración de [Webuzo](https://webuzo.com).

![Pantalla General del plugin, con estadísticas, datos de conexión y la última copia](docs/general-es.png)

> [!IMPORTANT]
> Antes de instalar o actualizar en un servidor de producción, asegúrate de tener una copia reciente del servidor. Las
> búsquedas se detienen mientras Typesense se actualiza, se reinicia o crea una copia: elige un momento de poco uso.

## Qué hace

- **Instalación en un paso** de la última versión estable como servicio del sistema, accesible solo desde el propio servidor.
- **Actualizaciones cuando tú quieras**, con copia automática y vuelta a la versión anterior si algo falla.
- **Copias de seguridad** que creas, restauras y borras desde el panel.
- **Claves limitadas** por aplicación, solo para buscar o para leer y escribir, con caducidad opcional.
- **Colecciones, búsqueda y sinónimos**: cambia esquemas, prueba consultas y gestiona conjuntos de sinónimos.
- **Memoria:** uso y límites, para que Typesense no deje al servidor sin RAM.
- **Estadísticas y registro** del servicio.
- Interfaz en **inglés y español**.

## Requisitos

- Webuzo 4.9.3 o superior (compruébalo con `webuzo -v`)
- Linux con systemd, x86_64 o aarch64, y glibc 2.30 o posterior, como AlmaLinux 9 o Rocky Linux 9
- Puertos locales 8107 y 8108 libres
- 1 GB libre en `/opt` y acceso HTTPS a GitHub y dl.typesense.org
- Al menos 2 vCPU; se recomienda un disco SSD
- RAM libre suficiente para todo el índice: consulta [Memoria](#memoria)

## Instalación

1. Descarga `typesense-X.Y.Z.zip` de la [última versión](https://github.com/ramplas/webuzo-typesense/releases/latest).
2. En Webuzo, abre **Plugins > Installed Plugins > Add New** y súbelo.
3. Activa el plugin. La instalación empieza sola y **Typesense** aparece en el menú de administración.

> [!NOTE]
> No uses **Source code (zip)** ni **Code > Download ZIP**: su carpeta tiene otro nombre, y el plugin debe ir en una
> llamada `typesense`.

## Memoria

> [!WARNING]
> Typesense mantiene todo el índice en RAM y no tiene un máximo por defecto. Si el servidor se queda sin memoria, Linux
> puede cerrar Typesense, MySQL u otro proceso, y tus sitios o Webuzo podrían dejar de responder.

### Cuánta necesitas

Según los [requisitos de Typesense](https://typesense.org/docs/guide/system-requirements.html), sin datos usa unos 20 MB. A partir de ahí:

| Datos | RAM aproximada |
| --- | --- |
| Campos que usas para buscar, filtrar u ordenar | De 2 a 3 veces su tamaño |
| Campos sin indexar | Ninguna, se quedan en disco |
| Vectores | 7 bytes × dimensiones × registros |
| Modelos de embeddings integrados | De 2 a 6 GB más |

Por ejemplo, 1 GB en esos campos necesita de 2 a 3 GB de RAM. Suma lo que ya usan Webuzo, MySQL y tus sitios.

### Cómo prevenirlo

Comprueba la RAM libre con `free -h` antes de importar muchos datos, e indexa solo los campos que uses para buscar,
filtrar u ordenar.

**General > Memoria** muestra lo que usan el servidor y Typesense, y **Límites de memoria** define dos cosas. Al guardarlas,
Typesense se reinicia si está funcionando.

| Límite | Qué hace |
| --- | --- |
| **Rechazar datos nuevos con poca memoria** | Cuando al servidor le quedan menos de unos 500 MB libres, las escrituras fallan con `OUT_OF_MEMORY`. Buscar y borrar sigue funcionando. Activo por defecto en instalaciones nuevas |
| **Máximo para Typesense** | Opcional. Si Typesense lo alcanza, Linux lo cierra y las búsquedas se detienen, pero MySQL y Webuzo siguen funcionando |

- La protección cuenta la memoria de todo el servidor y no limita lo que ya está cargado. 500 MB es lo máximo que
  [reserva Typesense](https://typesense.org/docs/30.2/api/server-configuration.html), sea cual sea el porcentaje. También impide crear claves hasta que haya espacio.
- Typesense no conoce su máximo, así que no rechaza datos al acercarse: el panel avisa a partir del 85 %. Deja margen
  para que el índice crezca.
- Si Typesense no arranca con los límites nuevos, se restauran los anteriores.
- En instalaciones anteriores a esta opción, pulsa **Buscar actualizaciones** una vez para ver la memoria y los límites.

### Si el servidor se queda sin memoria

1. Detén Typesense por SSH como root. Sus datos siguen en disco, pero las búsquedas dejan de funcionar:

   ```sh
   systemctl stop typesense-server
   ```

2. Confirma la causa. Si esto no muestra nada, puede ser otro problema:

   ```sh
   journalctl -k | grep -i "out of memory"
   ```

3. Si el panel de Webuzo no vuelve, reinícialo con `service webuzo restart`.
4. Amplía la RAM o libera la de otros servicios **antes** de iniciar Typesense: vuelve a cargar todo el índice.
5. Cuando funcione, borra las colecciones que no necesites y deja de indexar los campos en los que no buscas.

## Conectar una aplicación

Typesense escucha en `http://127.0.0.1:8108`. En **Claves**, crea una clave por aplicación y cópiala: solo se muestra
una vez, durante 10 minutos como máximo. Si la clave puede escribir, el panel prepara también las líneas del `.env`
para Laravel Scout.

Al navegador solo puede llegar una clave de solo búsqueda. La clave de administración está en `/etc/typesense/env`,
legible solo por root, y da control total.

## Conviene saber

- **Actualizaciones.** Cada madrugada se comprueba si hay versiones nuevas. Nunca se actualiza sin pedirlo.
- **Arranque.** Typesense reconstruye el índice en memoria. Con muchos datos puede tardar.
- **Copias.** El servicio se detiene mientras se copian los datos. Las copias no se borran solas: vigila el espacio
  de `/var/backups/typesense`.
- **Claves y copias.** Las claves forman parte de los datos. Restaurar una copia recupera también las claves de esa
  fecha, incluidas las que se hubieran revocado después.
- **Esquemas.** Cambiar un esquema hace esperar las escrituras en esa colección hasta que termina.
- **Sinónimos.** Van en conjuntos vinculados a las colecciones. Al borrar y recrear una colección, el vínculo se pierde
  salvo que esté en su esquema.

## Seguridad

- Los cambios los hace root. El panel lee con una clave interna de solo lectura, guardada en
  `/opt/typesense/panel/panel-key.json` y legible solo por root y el panel.
- Las claves nunca pasan por líneas de comandos, mensajes ni nombres de tareas.
- Typesense no publica SHA-256. El plugin comprueba el MD5 incluido en la descarga, que detecta daños; la
  autenticidad depende de HTTPS.
- Typesense funciona con un usuario propio, sin privilegios ni acceso a dispositivos, y solo puede escribir en
  `/var/lib/typesense` y en su carpeta temporal privada. Si instalaste el plugin antes de la 0.2.0, pulsa **Reiniciar**
  una vez para aplicarlo. Si Typesense no arranca así, se restaura la configuración anterior.
- Si editaste a mano el archivo del servicio, no se cambia. Para permitir otra carpeta, por ejemplo para snapshots,
  ejecuta `systemctl edit typesense-server`, añade estas líneas y reinicia Typesense:

  ```ini
  [Service]
  ReadWritePaths=/ruta/de/la/carpeta
  ```

## Línea de comandos

Ejecuta como root:

```sh
/usr/local/emps/bin/php /usr/local/webuzo/cli.php --typesense-check
```

| Opción | Qué hace |
| --- | --- |
| `--typesense-check` | Refresca el estado y busca una versión nueva |
| `--typesense-upgrade` | Actualiza Typesense |
| `--typesense-start`, `--typesense-stop`, `--typesense-restart` | Controla el servicio |
| `--typesense-backup` | Crea una copia |
| `--typesense-restore=ID` | Restaura una copia |
| `--typesense-delete-backup=ID` | Borra una copia |
| `--typesense-uninstall=typesense` | **Borra todo, sin preguntar** |

## Desinstalar

Desactivar el plugin detiene el servicio y conserva todo. Para eliminarlo del todo:

1. En **Desinstalar**, borra Typesense. Se eliminan el servicio, los datos, las copias, las claves y el usuario del
   sistema, **sin posibilidad de recuperación**.
2. Desactiva el plugin en **Plugins > Installed Plugins**.
3. Bórralo ahí. Si Webuzo no da esa opción, ejecuta como root:

   ```sh
   rm -rf /usr/local/webuzo/plugins/typesense
   ```

## Traducir

Copia `lang/es.php`, tradúcelo y suma el idioma en `lib/i18n.php`. La clave es el texto en inglés, así que lo que falte
por traducir se ve en inglés. El código debe seguir siendo compatible con PHP 7.4, la versión que usa Webuzo 4.9.3.

## Licencia

Desarrollado por [Ramplas](https://github.com/ramplas) con [licencia MIT](LICENSE).

Typesense es un programa aparte, con licencia [GPL-3.0](https://github.com/typesense/typesense/blob/main/LICENSE.txt). El plugin
lo descarga de su sitio oficial y no lo incluye. Este plugin no está vinculado a Typesense ni a Webuzo.
