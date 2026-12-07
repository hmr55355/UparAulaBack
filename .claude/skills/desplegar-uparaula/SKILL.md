---
name: desplegar-uparaula
description: "Publica UparAula (API Laravel y app React) en Hostinger con respaldo previo y comprobaciones, subiendo solo lo que cambió desde la versión publicada. Úsala cuando el usuario pida publicar, desplegar o subir UparAula a producción, o cuando haya que saber qué versión está publicada."
---

# Desplegar UparAula en Hostinger

Producción tiene **datos reales de estudiantes menores de edad**. **Antes del paso 3 pide aprobación explícita al usuario**, con la lista de commits y archivos que se publican y si hay migraciones. Una aprobación anterior no cuenta para un despliegue nuevo. Después, informa en español y sin jerga.

## Dónde vive cada cosa

| Qué | Dónde |
| --- | --- |
| Acceso | `ssh uparhogar-hostinger` (la misma cuenta que UparHogar) |
| Código de la API | `~/domains/upartechnology.com/uparaula` |
| Carpeta pública de la API (`uparaulaback.upartechnology.com`) | `~/domains/upartechnology.com/public_html/uparaulaback` (su `index.php` apunta a `../../uparaula`; su `.htaccess` es el de `public/` del repo) |
| App (`uparaula.upartechnology.com`) | `~/domains/upartechnology.com/public_html/uparaula` |
| Commit publicado | `~/domains/upartechnology.com/uparaula/.desplegado-backend` y `.desplegado-frontend` |
| Respaldos | `~/respaldos/uparaula-AAAAMMDD-HHMM/` (fuera de `public_html`, permisos 700) |

**El git del servidor no sirve para saber la versión**: está en `fe44204` (julio) porque el código se sube a mano. La versión publicada es la de los archivos `.desplegado-*`. Si faltan o hay duda, compara `git hash-object` de los archivos del servidor con `git rev-parse <commit>:<archivo>` de cada commit: el que más coincide es el publicado.

## 1. Revisar qué se va a publicar

```bash
B=$(ssh uparhogar-hostinger 'cat ~/domains/upartechnology.com/uparaula/.desplegado-backend')
git -C UparAulaBack diff --name-status "$B" main -- app bootstrap config database lang resources routes composer.json composer.lock public/.htaccess
```

- Los dos repositorios en `main`, sin cambios sin commit y con todo verde: `php artisan test` en la API y `npx tsc -b` y `npm run lint` en la app. Si se tocaron pantallas, corre antes la skill `verificar` de la app.
- Migraciones nuevas: las que aparezcan en `database/migrations` del diff. Compara con `ssh uparhogar-hostinger 'cd ~/domains/upartechnology.com/uparaula && php artisan migrate:status'`. Una que borre o cambie columnas se le explica al usuario antes de seguir.
- Un archivo con estado `D` (borrado) no lo quita la subida: se borra a mano en el servidor, después de confirmarlo con el usuario.

## 2. Respaldo

```bash
ssh uparhogar-hostinger 'bash -s' <<'EOF'
set -e
APP=~/domains/upartechnology.com/uparaula
DEST=~/respaldos/uparaula-$(date +%Y%m%d-%H%M)
mkdir -p "$DEST" && chmod 700 ~/respaldos "$DEST"
get() { grep -E "^$1=" $APP/.env | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
export MYSQL_PWD="$(get DB_PASSWORD)"
mysqldump --single-transaction --quick --no-tablespaces -h "$(get DB_HOST)" -P "$(get DB_PORT)" -u "$(get DB_USERNAME)" "$(get DB_DATABASE)" | gzip > "$DEST/base.sql.gz"
unset MYSQL_PWD
tar -czf "$DEST/frontend.tgz" -C ~/domains/upartechnology.com/public_html uparaula
zcat "$DEST/base.sql.gz" | tail -1
EOF
```

- La última línea debe decir `Dump completed`. Si no la dice, no se sigue.
- Las credenciales se leen del `.env` en el servidor y nunca pasan por la conversación.
- Antes de subir, respalda también los archivos de la API que se van a reemplazar: `tar -czf "$DEST/archivos-backend.tgz" <lista>` dentro de `$APP`.

## 3. API: solo lo que cambió

```bash
cd UparAulaBack
git diff --name-only -z --diff-filter=ACMR "$B" main -- app bootstrap config database lang resources routes composer.json composer.lock | xargs -0 git archive main | tar -tf -    # en seco: qué se va a subir
git diff --name-only -z --diff-filter=ACMR "$B" main -- app bootstrap config database lang resources routes composer.json composer.lock | xargs -0 git archive main | ssh uparhogar-hostinger 'cd ~/domains/upartechnology.com/uparaula && tar -xf - && echo SUBIDO'
```

- La lista pasa por `xargs -0`: una variable con varios archivos no se separa en zsh (así falló una vez y no subió nada). Con la lista vacía, `xargs` de macOS no ejecuta nada.
- Revisa la sintaxis de cada PHP subido en el servidor con `php -l`.
- Si cambió `composer.lock`: `composer install --no-dev --optimize-autoloader --no-interaction` en el servidor.
- Si hay migraciones: `php artisan migrate --force`. Nunca `fresh` ni `refresh`.
- En el servidor no hay caché de configuración ni de rutas: no hace falta `optimize`.
- Si cambió `public/.htaccess`: `git show main:public/.htaccess | ssh uparhogar-hostinger 'cat > ~/domains/upartechnology.com/public_html/uparaulaback/.htaccess'`.
- Comprueba que lo subido es lo de `main`: `git hash-object` de cada archivo en el servidor contra `git rev-parse main:<archivo>`.

## 4. App

```bash
cd FrontUparAula
npm run build    # usa .env.production
grep -lq "uparaulaback.upartechnology.com" dist/assets/*.js && ! grep -lq "localhost:8000" dist/assets/*.js && echo "URL de producción OK"
COPYFILE_DISABLE=1 tar --no-xattrs -C dist -czf - . | ssh uparhogar-hostinger 'cd ~/domains/upartechnology.com/public_html/uparaula && rm -rf assets && tar -xzf - 2>/dev/null; find . -name "._*" | wc -l'
```

- Si la URL no es la de producción, no se sube: `dist/` quedó compilado contra la API local.
- `npm run build` puede tardar varios minutos: ponlo en segundo plano.

## 5. Comprobar en producción

```bash
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://uparaulaback.upartechnology.com/api/auth/me   # 401
curl -sI -H "Accept: application/json" https://uparaulaback.upartechnology.com/api/auth/me | grep -iE "x-powered|nosniff"     # sin x-powered-by
curl -sI https://uparaula.upartechnology.com/ | grep -iE "content-security|nosniff|strict"
curl -s -X OPTIONS https://uparaulaback.upartechnology.com/api/auth/login -H "Origin: https://uparaula.upartechnology.com" -H "Access-Control-Request-Method: POST" -i | grep -i access-control-allow-origin
```

También abre `https://uparaula.upartechnology.com/login` con Playwright y confirma que no haya errores de consola ni bloqueos de la CSP. No entres con cuentas reales: un intento con datos falsos que reciba 422 prueba que la API se alcanza.

## 6. Cerrar

- Escribe los commits publicados:
  ```bash
  ssh uparhogar-hostinger "printf '%s\n' $(git -C UparAulaBack rev-parse main) > ~/domains/upartechnology.com/uparaula/.desplegado-backend; printf '%s\n' $(git -C FrontUparAula rev-parse main) > ~/domains/upartechnology.com/uparaula/.desplegado-frontend"
  ```
- Anota el despliegue en `docs/contexto-claude.md`, con su línea "Producción necesita" en "nada" o en lo que falte.
- Pídele al usuario que entre, abra una planilla y cierre sesión. Si algo falla, propón restaurar desde el respaldo; no improvises arreglos sobre producción.
- Commit y push solo con su aprobación.
