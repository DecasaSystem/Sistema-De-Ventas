# Flujo de ramas (Git Flow)

Cómo se mueve el código desde que se empieza a trabajar en algo hasta que
llega a producción. Vigente desde el 2026-12-15, cuando se borraron las más de
100 ramas viejas y el repo quedó solo con `main` y `develop`.

```
main      ──●───────────────────●──────●──   producción, cada ● lleva su tag
             \                 / \    /
release       \        ●──────●   \  /
               \      /        \   ●         hotfix
develop   ──────●────●──●───────●───●─────   integración
                 \  /  /
feature           ●   ●                      solo lo grande, se borra al unirla
```

## Las dos ramas fijas

- **`main`**: lo que está en producción. Un push aquí despliega Render
  (`decasa-api`) y Vercel (`decasa-app`). Nadie trabaja directo en `main`: solo
  recibe `release/…` y `hotfix/…`.
- **`develop`**: donde se trabaja todos los días, directo. Un push a `develop` **no**
  despliega producción.

Estas dos nunca se borran. Todas las demás son temporales.

## Las ramas temporales

| Rama | Sale de | Vuelve a | Para qué |
|---|---|---|---|
| `feature/nombre-corto` | `develop` | `develop` | solo algo grande, de varios días |
| `release/X.Y.Z` | `develop` | `main` **y** `develop` | preparar una versión |
| `hotfix/X.Y.Z` | `main` | `main` **y** `develop` | un bug de producción que no puede esperar |

## 1. Trabajar en algo

Lo normal (decisión del dueño, 2026-12-15) es directo en `develop`, sin una rama por
cada función:

```bash
git switch develop
git pull
# ... commits ...
git push                           # no despliega
```

Solo si es algo grande, que va a estar a medias varios días y no debe frenar una
salida a producción, lleva su rama:

```bash
git switch develop
git pull
git switch -c feature/nombre-corto
# ... commits ...
```

Al terminar, se une a `develop` y **se borra la rama**:

```bash
git switch develop
git pull
git merge --no-ff feature/nombre-corto
git push
git branch -d feature/nombre-corto
```

`--no-ff` deja un commit de unión, así se ve qué commits fueron de cada tarea.
Si la rama se subió a GitHub, también se borra allá:
`git push origin --delete feature/nombre-corto`.

Si la rama dura más de un par de días, traer lo nuevo seguido para que no choque
al final: `git merge develop`.

## 2. Sacar una versión a producción

```bash
git switch develop
git pull
git switch -c release/1.1.0
# solo pruebas y arreglos de última hora, nada nuevo
git switch main
git pull
git merge --no-ff release/1.1.0
git tag -a v1.1.0 -m "Versión 1.1.0"
git push origin main v1.1.0        # <- esto despliega
git switch develop
git merge --no-ff release/1.1.0
git push
git branch -d release/1.1.0
```

El push a `main` redespliega Render y corta lo que los vendedores estén haciendo
en ese momento: escoger una hora tranquila.

## 3. Arreglo urgente en producción

```bash
git switch main
git pull
git switch -c hotfix/1.1.1
# ... el arreglo ...
git switch main
git merge --no-ff hotfix/1.1.1
git tag -a v1.1.1 -m "Versión 1.1.1"
git push origin main v1.1.1        # <- esto despliega
git switch develop
git merge --no-ff hotfix/1.1.1     # para que no se pierda en la próxima versión
git push
git branch -d hotfix/1.1.1
```

## Números de versión

`vMAYOR.MENOR.ARREGLO`: sube el último en un `hotfix`, el del medio en una
`release` normal, y el primero en un cambio muy grande.

## Nombres de commit

`tipo(alcance): mensaje corto`, en español:

```
feat(produccion): producir contra stock para la Reserva de Fábrica
fix(reportes): la cartera de Tiendas contaba órdenes canceladas
chore(datos): mover la orden #1241 de fecha
```

Tipos: `feat`, `fix`, `chore`, `docs`, `refactor`.

## Antes de unir a develop o a main

- `decasa-api`: `php artisan test` en verde.
- `decasa-app`: `npm run build` sin errores.
- Si la rama trae migración nueva, decirlo: en Render corre sola al desplegar
  (`entrypoint.sh`).

## Para que no se vuelvan a acumular ramas

- Una rama vive lo que dura su tarea: al unirla, se borra.
- Las sesiones de Claude Code en un worktree crean su propia rama `claude/…`. Al
  terminar, ese trabajo se pasa a `develop` y se borran la rama y el worktree.
- De vez en cuando: `git fetch --prune` y `git branch --merged develop` muestran
  lo que ya se puede borrar.
