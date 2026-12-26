# Euro-Office

Fork propio del conector de Euro-Office para Nextcloud: edición en línea de documentos, planillas y presentaciones.

[![Estado de CI](https://github.com/APS-Conecta/eurooffice/actions/workflows/phpunit.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/eurooffice/actions/workflows/phpunit.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/eurooffice)](https://github.com/APS-Conecta/eurooffice/releases/latest)
[![Licencia AGPL-3.0-only](https://img.shields.io/badge/licencia-AGPL--3.0--only-blue)](https://github.com/APS-Conecta/eurooffice/blob/main/LICENSE)

![Documento abierto en el editor de Euro-Office dentro de Nextcloud](https://aps-conecta.github.io/documentation/_images/eurooffice.png)

## Qué hace

- Abre y edita en línea, desde Archivos, documentos de texto, planillas y presentaciones en el editor de un servidor de documentos de Euro-Office (Euro-Office DocumentServer), que se instala aparte.
- Comprueba la conexión con ese servidor con `occ eurooffice:documentserver --check`; una tarea en segundo plano repite la comprobación y avisa a los miembros del grupo `admin` cuando el servidor deja de responder.
- Respecto del original, la aplicación y su sección de las configuraciones de administración se llaman «Euro-Office» en lugar de «Nextcloud Office».
- Respecto del original, se publica como versión firmada en las versiones de este repositorio, verificable con la clave pública de aplicaciones de la suite (`apps.pub`), y no en la tienda de aplicaciones de Nextcloud.
- Respecto del original, la dirección interna del servidor de documentos (DocumentServer) se normaliza para terminar en exactamente una barra final, de modo que las direcciones con o sin ella funcionan igual.
- Respecto del original, el editor abierto en la misma pestaña deja visible la barra superior de la suite y ocupa el resto de la ventana bajo ella, en lugar de cubrir la pestaña completa; las páginas de un enlace público siguen como en el original. Este cambio se retira cuando el original deje de ocultar la barra superior en ese modo.
- Respecto del original, el selector del editor no tiene la entrada «Assistant».

## Estructura

```text
eurooffice/
├── .github/        flujos de CI y de publicación, y esta página
├── appinfo/        manifiesto de la aplicación (info.xml) y rutas
├── assets/         submódulos de formatos y de plantillas de documentos vacíos
├── css/            estilos
├── img/            íconos de la aplicación y de los formatos
├── l10n/           traducciones de la interfaz
├── lib/            servidor en PHP: controladores, comando occ y tarea en segundo plano
├── licenses/       licencias de las dependencias empaquetadas
├── screenshots/    capturas del original
├── src/            interfaz en JavaScript y Vue
├── templates/      plantillas de las páginas
├── tests/          pruebas unitarias en PHPUnit
├── vendor-bin/     Mozart, que encapsula firebase/php-jwt en lib/Vendor/
├── CHANGELOG.md    registro de cambios de este repositorio y del original
├── NOVEDADES.md    novedades de cada versión, en español
├── README.md       README del original, sin cambios
├── RELEASING.md    publicación de versiones del original, que este fork no usa
├── composer.json   dependencias y scripts de PHP
└── package.json    dependencias y scripts de JavaScript
```

## Requisitos

- Nextcloud 33 a 36 (`appinfo/info.xml`); CI prueba con las ramas `stable33`, `stable34`, `stable35` y `master`.
- Un Euro-Office DocumentServer que Nextcloud y los navegadores alcancen y que pueda enviar solicitudes a Nextcloud.
- PHP 8.1, 8.2, 8.3 u 8.4, la matriz de `.github/workflows/lint-php.yml`.
- Para instalar: `curl`, `signify-openbsd`, `sha256sum` y `tar`.
- Para desarrollar: Git, Node.js 24 con npm 11.3 o posterior, Composer 2 y PHP_CodeSniffer (`phpcs`).

## Instalación

### En la suite

La suite APS Conecta Gestión instala este fork desde la versión firmada que publica este repositorio, en lugar del conector de la tienda de aplicaciones de Nextcloud; vea [gestion-aio](https://github.com/APS-Conecta/gestion-aio).

### En un Nextcloud 34 existente

Desde la última versión firmada:

```bash
base=https://github.com/APS-Conecta/eurooffice/releases/latest/download
curl -fsSL -O "$base/eurooffice.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf eurooffice.tar.gz -C "$nc/apps"
sudo chown -R www-data:www-data "$nc/apps/eurooffice"
sudo -u www-data php "$nc/occ" app:enable eurooffice
```

Después, indicar la dirección del servidor de documentos en las configuraciones de administración, sección «Euro-Office».

## Inicio rápido de desarrollo

1. Clonar el repositorio con sus dos submódulos: `git clone --recurse-submodules https://github.com/APS-Conecta/eurooffice.git && cd eurooffice`.
2. Instalar las dependencias de JavaScript y compilar la interfaz: `npm ci && npm run build`.
3. Revisar el estilo de JavaScript y de CSS: `(cd src && npx eslint *.js && npx stylelint ../css/*.css)`.
4. Instalar las dependencias de PHP, con `firebase/php-jwt` encapsulado en `lib/Vendor/`: `composer install`.
5. Revisar la sintaxis de PHP: `find appinfo lib templates tests -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null`.
6. Revisar el estilo de PHP: `phpcs --standard=./ruleset.xml --extensions=php,module,inc,install --ignore=node_modules,bower_components,vendor,3rdparty,Migration --warning-severity=0 ./`.
7. Ejecutar las pruebas unitarias desde `apps/eurooffice` de un servidor Nextcloud de desarrollo, con PHPUnit instalado en su `vendor-bin/phpunit`: `composer test`.

## Publicación de versiones

Una versión es una etiqueta `v` más la versión de `appinfo/info.xml`; `.github/workflows/release.yml` llama al flujo compartido de la organización, que la compila, la empaqueta, la firma y la publica.

1. Fijar la versión nueva en `appinfo/info.xml`, solo con números separados por puntos y un parche por encima de la mayor entre la etiqueta más reciente del original incorporada al fork y la última etiqueta `v*` del fork (tras la v11.0.8 del fork, incorporar la etiqueta v11.0.7 del original da 11.0.9):

   ```bash
   sed -i 's|<version>11.0.8</version>|<version>11.0.9</version>|' appinfo/info.xml
   ```

2. Escribir en `NOVEDADES.md` la sección `## 11.0.9 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla) y fusionar el pull request de la versión en `main`.
3. Crear y publicar una etiqueta anotada desde `main`; solo un administrador de la organización puede crear una etiqueta `v*` (conjunto de reglas `v-tags-owner-only`):

   ```bash
   git switch main
   git pull
   git tag -a v11.0.9 -m v11.0.9
   git push origin v11.0.9
   ```

4. Aprobar la ejecución como revisor obligatorio del entorno `release`: el flujo comprueba que la etiqueta coincida con `appinfo/info.xml`, firma `SHA256SUMS` con la clave de aplicaciones, la comprueba contra `apps.pub` de la suite y publica `eurooffice.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [eurooffice](https://aps-conecta.github.io/documentation/desarrollo/eurooffice.html): la página del repositorio en el sitio, con lo que la suite configura en Euro-Office.
- [Novedades de eurooffice](https://aps-conecta.github.io/documentation/proyecto/novedades/eurooffice.html): los cambios visibles, agrupados por versión.

## Proyecto original

Este repositorio es un fork del conector de Euro-Office para Nextcloud: [Euro-Office/eurooffice-nextcloud](https://github.com/Euro-Office/eurooffice-nextcloud), con su [README](https://github.com/Euro-Office/eurooffice-nextcloud/blob/main/README.md). El `README.md` de la raíz de este repositorio es el del original, sin cambios, tal como está en el último commit del original que incorpora el fork. Lo que este fork cambia está en la [comparación con el original](https://github.com/Euro-Office/eurooffice-nextcloud/compare/main...APS-Conecta:eurooffice:main).

## Licencia

`AGPL-3.0-only`, en [LICENSE](https://github.com/APS-Conecta/eurooffice/blob/main/LICENSE). Vea el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
