# Skills de diseño de Emil Kowalski

De [emilkowalski/skills](https://github.com/emilkowalski/skills) (MIT; [novedades](https://aiforui.dev/skills/changelog)), versión 2.0. Son copias de
verdad, no enlaces, para que funcionen en la nube y en Windows. **Asesoran: si chocan con `design.md`, manda este repo.**

Se llaman con `/nombre` y lo que quieras mirar, o pidiéndolo con palabras. Las marcadas con ✋ solo se lanzan si las pides tú.

| Skill | Para qué | Ejemplo |
|---|---|---|
| `emil-design-eng` | Crear o pulir una animación o un detalle: botón, menú, diálogo, aviso… | `/emil-design-eng el botón de guardar` |
| `improve-animations` | Las animaciones que ya hay. Seis modos (abajo) | `/improve-animations review` |
| `break-ui` | Romper una pantalla con datos del peor caso: nombres larguísimos, listas vacías, cifras enormes | `/break-ui la ficha de una persona` |
| `fix-layout-shift` | Que nada salte al cargar ni al tocar | `/fix-layout-shift la portada` |
| `mobile-native` | Que la web se sienta app en el móvil: zoom al escribir, toques, muescas, 100vh | `/mobile-native` |
| `ui-research` | Mirar cómo lo resuelven los mejores antes de construir, y una recomendación | `/ui-research selector de fechas en móvil` |
| `prototype` ✋ | Varias versiones distintas de una pieza para elegir | `/prototype la tarjeta de un evento` |
| `ask-emil` ✋ | No sabes cuál usar: te dice cuál | `/ask-emil la lista va a tirones` |
| `find-me-a-prompt` ✋ | Mira el proyecto y propone hasta tres prompts de aiforui.dev que le vengan bien; lanza el que elijas | `/find-me-a-prompt` |

`improve-animations` tiene seis modos: `review` (revisa un cambio y dice si pasa), `audit` (toda la app, deja planes), `find` (qué debería
animarse), `remove` (quita lo que sobra), `interrupt` (lo que salta si lo cortas a medias) y `performance` (por qué va a tirones).

Nombres de antes (2.0, 25/12/2026): `/review-animations`, `/find-animation-opportunities`, `/remove-animations`, `/interrupt-ui` y
`/animation-performance` son modos de `/improve-animations`; `/animate` es `/emil-design-eng`.

Las otras skills de esta carpeta (`improve-ui`, `fixing-accessibility`…) son enlaces a `.agents/skills/` y no son de Emil.

## Actualizarlas

```bash
npx skills@latest update -p -y emil-design-eng improve-animations break-ui fix-layout-shift mobile-native ui-research prototype ask-emil find-me-a-prompt
```

La versión exacta queda en `skills-lock.json`. No las edites aquí: se pierde al actualizar. Para añadir otra:
`npx skills@latest add emilkowalski/skills -s <nombre> -a claude-code --copy`.
