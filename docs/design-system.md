# Sistema de diseño del Área Privada (Comunica / MCM)

> **Relación con [`design.md`](../design.md):** `design.md` es **la ley** —qué se
> decide y por qué, para las dos superficies de Comunica—. Este documento es **el
> manual de la casa**: dónde está cada cosa en ESTE repo. Si los dos dicen algo
> distinto sobre una decisión de diseño, manda `design.md`; sobre dónde vive un
> fichero o una clase, manda este.
>
> **Para quién es esto:** cualquier persona o agente de IA que tenga que tocar la
> interfaz del área privada. Léelo ANTES de escribir CSS o HTML nuevo. Si sigues
> estas reglas, lo que hagas se verá "del sistema" sin esfuerzo; si no las sigues,
> se notará a la primera.

---

## 1. Principios (en orden de prioridad)

1. **Mobile-first.** La mayoría de familias entra desde el móvil vía enlace de
   email. Todo se diseña primero a 375–390px y luego se enriquece en escritorio.
   **Las reglas concretas (breakpoints, tarjetas, densidad, táctil, cómo
   verificar) están en la §11 — léela antes de maquetar nada.**
2. **Un solo lugar para los colores:** los design tokens del bloque `:root` de
   [`css/custom-style.css`](../css/custom-style.css) (sección 1). **Nunca** se
   escriben colores de marca a pelo en reglas nuevas: usa `var(--primary-color)`,
   `var(--grad-brand)`, etc.
3. **Claridad antes que efecto.** Hay glassmorphism y micro-animaciones, pero
   siempre al servicio de la jerarquía. Animaciones de 150–450ms con las curvas
   `var(--ease-out)` / `var(--ease-spring)`; y TODO respeta
   `prefers-reduced-motion` (sección 18 lo anula globalmente).
4. **El CSS del plugin no se escapa.** Toda regla va acotada a
   `.stic-container`, `.stic-tab-content` o `.stic-auth-shell`. Un selector
   global (`button`, `input`, `*`) rompe el tema de WordPress (ya pasó: ver
   PLAN.md "Fuga de estilos al tema").
5. **Tema claro Y oscuro, automáticos.** El área sigue al dispositivo por
   defecto. **Todo se tematiza redefiniendo TOKENS** (sección 44), nunca
   reescribiendo reglas: si una regla nueva usa `var(--…)`, el modo oscuro le
   sale gratis. Nunca un color literal en una regla nueva, y **jamás** un color
   en un atributo `style=` (un inline gana a todo y no hay forma de tematizarlo).
   No añadas bloques `prefers-color-scheme` nuevos: el CSS se engancha a
   `data-stic-scheme`, que ya resuelve el automático. Ver §10.

## 2. Dónde vive cada cosa (orden de carga = orden de prioridad)

| Archivo | Papel | ¿Se toca? |
|---|---|---|
| `css/stic-base.css` | Capa base consolidada (UI-15: fusión de los dos ficheros base que había antes, `stic-style` y `stic-modern-style`, en ese orden; **ninguno de los dos existe ya como fichero**) | ⚠️ solo arreglos |
| `css/selectize.css` | Librería multiselect | ❌ |
| `js/fullcalendar/lib/main.css` | Calendario | ❌ |
| `css/custom-style.css` | **LA capa premium. Carga la última: aquí mandas tú.** | ✅ SIEMPRE aquí |

**Modo app (`?app=1`)**: cualquier URL del área con `?app=1` activa una cookie
(30 días) que oculta el header/footer/admin-bar del tema (clase
`body.sticpa-app-mode`, CSS en `sticpa_app_mode_css()`); `?app=0` lo desactiva.
Pensado para la WebView de la app: arranca con `…/?token=XXX&app=1`.
**En móvil este es el caso NORMAL, no la excepción**: el área se ve casi siempre
dentro de la app MCM. Diseña para ahí primero y lee
[`docs/comunica/CONTRATO-APP-WEBVIEW.md`](comunica/CONTRATO-APP-WEBVIEW.md).
El modo app y el tema viven juntos en
[`inc/stic-theme.php`](../inc/stic-theme.php).

El versionado de caché es automático (`filemtime`): al desplegar, el navegador
recarga el CSS/JS solo. No hace falta tocar versiones.

`custom-style.css` está organizado en **secciones numeradas con cabecera en
comentario**. Para añadir un componente nuevo: crea una sección nueva AL FINAL
con su número y nombre, no lo mezcles dentro de otra.

## 3. Design tokens (la fuente de la verdad)

Definidos en `:root` de `custom-style.css` §1. Los importantes:

```css
--primary-color:  #1c6fb3;  /* azul Comunica    */
--secondary-color:#9d1e74;  /* magenta Consolación */
--accent-color:   #6c4b9e;  /* violeta puente   */
--grad-brand      /* degradado azul→violeta→magenta (botones, nav, avatares) */
--grad-brand-rev  /* el inverso (alternancia visual en tarjetas pares) */
--grad-brand-soft /* fondo suave de hover */
--surface / --surface-2      /* blanco / gris azulado muy claro */
--shadow-xs … --shadow-xl    /* elevaciones; --shadow-glow = halo del campo con :focus */
--focus-ring      /* anillo del :focus-visible (teclado); también en §44.a */
--radius-sm … --radius-2xl, --radius-full
--font-family     /* Inter + system stack */
--ease-out / --ease-spring   /* curvas de animación */

--on-brand         /* texto ENCIMA de un relleno de marca: blanco FIJO en los dos
                      temas. No uses --white: en oscuro vale #16171a. */
--brand-blue-fixed /* el azul de marca SIN tematizar, para cuando el fondo es
                      blanco de verdad (encima de un degradado). No uses
                      --primary-color: en oscuro se aclara y no llega a AA. */
```

Los grises (`--gray-50`…`--gray-900`) viven también en ese `:root` único de
`custom-style.css` §1 (antes estaban en `stic-modern-style.css`, un fichero que
**ya no existe**: lo consolidó UI-15 y el plan 018 fase 1 movió sus tokens aquí). **Regla de oro: para recolorear el área entera solo se
editan `--primary-*` y `--secondary-*`.**

### Escala visual
- **Texto**: etiquetas de campo `0.82–0.95rem/600`, cuerpo `0.9–1rem`, títulos
  de página `clamp(1.4rem, 3vw, 1.85rem)/800` con barra de acento izquierda
  (automática vía `.stic-tab-content > h3`).
- **Espaciado**: los paddings usan `clamp()` (p. ej. `clamp(1.1rem, 2.5vw, 1.6rem)`
  en tarjetas). Targets táctiles ≥ 44px (inputs 52px de alto mínimo).
- **Elevación**: reposo `--shadow-xs/sm`; hover `--shadow-md/lg` + `translateY(-2px…-6px)`.

## 4. Componentes existentes (REUTILIZA, no reinventes)

| Componente | Clases | Dónde está |
|---|---|---|
| Barra de navegación + identidad | `.stic-nav`, `.stic-nav-bar`, `.stic-account`, `.stic-avatar` | §6-7 CSS · `menu.php` |
| Selector rápido de participante | `.stic-part-switch`, `.stic-part-option` | §33 CSS · `menu.php::sticpa_participant_switcher_html()` |
| Menú overflow "Más" | `.stic-nav-more*` | §6-7 CSS · `js/stic-ui.js::layoutNav` |
| Dashboard de tarjetas | `.stic-dashboard-grid`, `.stic-dash-card` | §8 CSS · `pages/single_stic_home.php` |
| Formularios (tarjetas por sección, 2 col escritorio) | `.stic-form`, headers `h5` | §9, 20, 22 CSS · `inc/stic-formController.php` |
| Tooltips de ayuda ⓘ | `.stic-info`, `.stic-info-tip` (fixed, posicionado por JS con clamping al viewport — nunca se cortan) | §29 CSS · clave `'help'` del motor · `stic-ui.js::positionInfoTip` |
| Consentimiento con switch | `.stic-consent` (frase + checkbox-toggle + enlace "Ver condiciones"; hidden con '0' para guardar No al desmarcar) | §38 CSS · ver sección RGPD de `single_stic_comunica_perfil.php` |
| Cropper de fotos | modal `.stic-crop-card` (arrastrar/pinch/zoom, JPEG 800×800 de vuelta al input) | §39 CSS · `js/stic-cropper.js` (se engancha solo a inputs de imagen) |
| Nota de alerta ámbar | `.stic-form-note.stic-note-warning` | §29 CSS |
| Hint bajo el campo | `.stic-field-hint` | §29 CSS · clave `'hint'` |
| Nota de sección | `.stic-form-note` (+ `.stic-note-soft`) | §29 CSS · tipo `'note'` |
| Enlace a un texto legal o a un trámite (píldora) | `.stic-legal-link` | §30 CSS · ver `single_stic_comunica_monitor.php` |
| Tarjetas de opción (radio) | `.stic-option-grid`, `.stic-option-card` | §31 CSS · ver `single_stic_comunica_monitor.php` |
| Selección de participante | `.stic-profiles-grid`, `.stic-profile-card` | §32 CSS · `pages/single_stic_profile_selection.php` |
| **Ficha de registro (LA unidad de registro)** | `.stic-rec-*` — tarjeta, rejilla, cápsula, chip con tono, importe, acción rápida, ficha con cabecera, barra de progreso y avisos | §49 + §56 CSS · **`inc/stic-record-view.php`** |
| Asistencia de un hijo | `.stic-asis-*` — anillo, tarjeta de la portada y un sello por sesión (lleno, vino; hueco, no vino). De una sesión sin lista **no se dice nada** | §69 CSS · `inc/stic-asistencia.php` |
| Dropzone de archivos | `input[type=file]` + badge `.stic-file-uploaded-badge` | §26 CSS |
| Toggle Sí/No (checkbox) | `input[type=checkbox]` estilizado como switch | §25 CSS |
| Modal de confirmación | `.stic-modal-*` | §53 CSS · `js/stic-utils.js::confirmDelete` |
| Estado vacío | `.stic-empty-state` | §28 CSS |
| Botones | `.stic-button` (primario degradado), `.stic-back-button` (secundario), `.stic-danger-button` (peligro), `.stic-soft-btn` (suave), `.stic-legal-link` (píldora outline) | §11, 23 CSS |
| Overlay de carga | `.stic-loading-overlay` (form con clase `stic-loading-form` + `data-loading-text`) | §5 CSS · `js/stic-ui.js` |
| Auth / login | `.stic-auth-shell`, `.stic-auth-tabs`, `.stic-auth-view`, `.stic-field` | §3-4, 24, 34 CSS |
| Control de apariencia (Auto/Claro/Oscuro) | `.stic-appearance*` | §44.j CSS · `sticpa_appearance_switch_html()` |
| Aviso ámbar en línea del motor | `.stic-warning-card` | §47 CSS |
| Campo bloqueado (viene del CRM) | `.stic-locked-field` — hoy no lo pinta ninguna pantalla; es el que pide design.md §6.5 | §47 CSS |

### 4.1 La ficha de registro (`stic-rec-*`) — empieza SIEMPRE por aquí

Todo lo que sea **un registro del CRM** (un evento, una inscripción, un pago, un
compromiso, un documento, una sesión, una asistencia) se pinta con
[`inc/stic-record-view.php`](../inc/stic-record-view.php). Es **declarativo**: la
página dice QUÉ se enseña y el componente decide CÓMO.

```php
// Un listado
$html .= sticpa_record_list_html(array(
    array(
        'url'    => '?internalpage=…&action=detail&id=…',
        'ts'     => $startTs,          // cápsula día/mes
        'kind'   => 'PDF',             // …o texto corto, si no hay fecha
        'icon'   => 'card',            // …o un icono, si no hay ninguna de las dos
        'name'   => 'Cuota de agosto',
        'lines'  => array(array('icon' => 'card', 'text' => 'Domiciliación')),
        'chips'  => array(array('label' => $etiqueta, 'tone' => $tono)),
        'amount' => '20,00 €', 'amount_note' => 'Mensual',
        'quick'  => array('label' => 'Descargar X', 'url' => …, 'icon' => 'download'),
        'is_past' => false,            // apaga la tarjeta
    ),
));

// Una ficha
$html .= sticpa_record_detail_html(array(
    'back' => array('url' => …, 'label' => 'Mis pagos'),
    'title' => …, 'meta' => …, 'chips' => …,
    'headline' => array('label' => 'Importe', 'text' => '120,00 €', 'sub' => …),
    'notes' => array(array('tone' => 'danger', 'text' => …)),
    'progress' => array('label' => 'Este año', 'value' => 160, 'max' => 240,
                        'value_txt' => '160,00 €', 'max_txt' => '240,00 €'),
    'facts' => array(array('icon' => 'euro', 'label' => …, 'text' => …)),
    'sections' => array(array('title' => …, 'body' => …, 'raw' => false)),
    'actions' => array(array('label' => …, 'url' => …, 'primary' => true)),
    'cta_note' => …,
));
```

**Tres reglas las hace cumplir el componente**, no tu buena voluntad: una sola
acción principal por pantalla, ni una etiqueta sin dato detrás, y todo escapado
salvo lo que declares `'raw'`. Están cubiertas por `tests/RecordViewTest.php`.

**Decisiones ya tomadas, para no volver a discutirlas:**

- **La tarjeta que enlaza a su ficha NO lleva además un botón que haga lo
  mismo.** Se probó dos veces en Inscripciones («Ver la inscripción», «Ver la
  actividad») y las dos se quitó: son ~50px por tarjeta y un degradado de marca
  por fila, que con tres registros deja de firmar nada. Barra de acciones solo
  si lleva a OTRO sitio.
- **Si hay algo que hacer que no es abrir el registro** (descargar, llamar), es
  `'quick'`: un botón redondo de 44px al lado, no una barra.
- **El botón `'quick'` es HERMANO del enlace de la tarjeta, nunca hijo.** Un
  `<a>` dentro de otro `<a>` es HTML inválido y el navegador cierra el de
  fuera. Ya pasó.
- **El tono del chip sale de `sticpa_record_status_tone()`, que mira la CLAVE
  interna y no la etiqueta**, y **ante la duda devuelve neutro**. Cuidado con
  las negaciones: `no_attended` contiene `attended` y `not_paid` contiene
  `paid`. La función ya lo trata; si tocas sus raíces, no rompas eso.
- **Las etiquetas de los desplegables salen del CRM** con
  `sticpa_record_enum_label($definition, $campo, $clave)`, sobre una definición
  cacheada 6h (`sticpa_cached_field_definition`). Nunca se enseña la clave cruda.

**Verificación**: hay arneses de render offline listos en `tests/manual/`
(`render-record-view.php`, `render-registrations.php`, `render-payments.php`,
`render-docs-sessions.php`). Se ejecutan con `php … > /tmp/x.html` y se capturan
con Chromium. **De ahí salieron casi todos los cambios de diseño de estos
módulos** — ver §11.8.

### Iconos
SVG inline con `stroke='currentColor'`, 24×24, stroke-width 2. Generales en
`sticpa_icon()` y por sección en `sticpa_section_meta()` (ambos en
`sinergiacrm-private-area.php`). **Nunca** fuentes de iconos ni imágenes.
Sección nueva ⇒ añade su icono+descripción a `sticpa_section_meta()` y el menú
y el dashboard la pintan solos.

## 5. El motor de formularios (cómo montar pantallas)

Cada pantalla de `pages/single_*.php` declara `$fieldList` y llama a
`makeForm()`. Claves disponibles por campo (ver cabecera de
[`inc/stic-formController.php`](../inc/stic-formController.php)):

```php
$fieldList[] = array(
    'name' => 'campo_del_crm_c',      // idéntico al nombre en el CRM
    'label' => __('Etiqueta', 'sticpa'),
    'type' => 'text|select|textarea|multienum|date|header|note|html|hidden…',
    'required' => false,               // el flag del CRM no es fiable: sé explícito
    'help' => __('Tooltip ⓘ…', 'sticpa'),      // QUÉ se pide (admite <br>, <strong>)
    'hint' => __('Formato AAAA…', 'sticpa'),   // línea gris bajo el campo
    'placeholder' => 'AAAA',
    'attributes' => array(
        'inputmode' => 'numeric', 'maxlength' => '4', 'autocomplete' => 'bday',
        'data-visible-when' => 'otro_campo:valor1|valor2',  // campo condicional
    ),
);
```

Claves adicionales:
- `'yearOnly' => true` — para campos DATE del CRM que en realidad son "un año":
  el usuario ve/edita solo `AAAA`; al guardar se convierte en `AAAA-01-01`
  (convenio interno, nunca se muestra). Motor emite un hidden
  `stic_year_only_fields[]` y `sticpa_apply_year_only_fields()` (stic-action.php)
  hace la conversión. Usados hoy: `ajmcm_mcm_desde_c`, `ajmcm_monitor_desde_c`.

Comportamientos automáticos del formulario:
- **Secciones colapsables**: cada `h5` pliega su tarjeta y el estado se guarda
  en localStorage por página+sección (`bindCollapsibleSections`, stic-ui.js).
  Los `required` de una sección plegada se desactivan mientras no se ve.
- **Alertas accionables** (`.stic-alert stic-alert--warning`): p. ej. el aviso
  de Certificado de Delitos Sexuales pendiente (modo manual sin archivo), que
  sale en la home y en Monitor/a — `sticpa_monitor_ds_pending()` +
  `sticpa_ds_pending_alert_html()` en inc/stic-comunica-roles.php.

Reglas de UX de formularios:
- **Secciones** con `type => 'header'` (cada una se pinta como tarjeta).
- **Texto introductorio** de sección con `type => 'note'` (variante
  `'classes' => 'stic-note-soft'` para avisos suaves).
- **Tooltips**: replican los `info-icon` de los formularios públicos de
  Comunica. Si el formulario original tenía tooltip, aquí también.
- **Campos año**: `placeholder 'AAAA'` + `inputmode numeric` + `maxlength 4`.
- **Móvil/teclados**: usa `inputmode` y `autocomplete` SIEMPRE que exista
  (email, tel, postal-code, bday, name…).
- **Condicionales**: `data-visible-when` (lo resuelve
  `js/stic-ui.js::bindConditionalFields`; oculta el `<li>` y desactiva su
  `required` mientras no se ve).

## 6. Perfiles de familia (participantes)

> **La regla de oro**: a un familiar que SOLO es familiar no se le enseña un
> área privada suya, porque no la tiene. Se le lleva a la de su hijo o hija.

Todo esto vive en **[`inc/stic-family.php`](../inc/stic-family.php)**, que es la
única fuente. Antes estaba repartido entre el login, el menú, la pantalla de
selección y la home, y cada sitio decidía por su cuenta.

### 6.1 `scp_user_adult` NO significa "es mayor de edad"

Es el error de lectura más caro de este código. Lo calcula `check_user_adult()`,
que pregunta al CRM si esa persona tiene a alguien **a su cargo** y devuelve
`true` cuando **no** tiene a nadie:

| Valor | Significa |
|---|---|
| `true` | Entra por sí misma, no representa a nadie |
| `false` | **Es familiar**: tiene participantes a cargo |

Un padre de 45 años sale `false`. La clave no se renombra porque vive en cookies
de sesión de un año: **usa `sticpa_es_familiar()`**.

### 6.2 Los tres casos

| Caso | Audiencia | Qué ve |
|---|---|---|
| Familiar **y nada más** | `familiar` | Solo sus datos: contacto, dirección, forma de pago, contraseña. Ni eventos, ni inscripciones, ni pagos — no son suyos |
| Familiar **viendo a un hijo** | `participante` | El área entera, con los datos del hijo. El título dice su nombre («Datos de Lucía») |
| Familiar **que además es del MCM**, o miembro a secas | `miembro` | Lo de cualquier miembro. **Manda el rol**, no la familia |

`sticpa_viewing_context()` responde las tres, y `sticpa_profile_audience()` es
el nombre antiguo que delega en ella.

> Ojo con el tercer caso: el rol que hay en sesión es el del **perfil activo**,
> así que tras elegir participante es el del hijo. El rol de quien ha iniciado
> sesión se guarda aparte (`scp_tutor_es_miembro`) nada más entrar. Sin eso, una
> monitora dejaba de serlo al abrir la ficha de su hija.

> **Y ser MIEMBRO no es lo mismo que tener ROL.** `sticpa_get_comunica_role()`
> solo sabe decir 'monitor' o 'laico', porque su mapa existe para decidir si se
> enseñan «Pasar lista» y «Mis grupos». Una madre con
> `stic_relationship_type_c = ^familiar_menor^,^grupo^` tiene su grupo y es del
> Movimiento, pero no es ni monitora ni laica: el mapa devolvía `''` y la
> dábamos por «solo familiar». La pregunta correcta la responde
> `sticpa_es_miembro_por_tipo_de_relacion()`: **¿dice su tipo de relación algo
> más que “soy familiar de un menor”?** Pasó en producción el 08/09/2026.

### 6.3 A dónde se aterriza (`sticpa_landing_page`)

| Quién | A dónde |
|---|---|
| No es familiar | Su home |
| Familiar **y** miembro del MCM | Su home (para ver a sus hijos, el selector de la barra) |
| Familiar a secas, **un** participante | **Directo a la ficha del participante.** Una pantalla de «elige» con una sola opción es un toque para decir algo que ya sabíamos |
| Familiar a secas, **varios** | La pantalla de selección |

### 6.4 Qué se enseña (`sticpa_visible_sections`)

Filtra las secciones del menú **y de la home** (la misma función en los dos
sitios, para que no digan cosas distintas). Con audiencia `familiar` deja solo
sus datos, y la lista es **blanca**: una sección nueva en el menú no aparece en
el área de un familiar hasta que alguien decide a conciencia que le corresponde
(filtro `sticpa_secciones_del_familiar`).

### 6.5 El dinero: quién paga y quién recibe

SinergiaCRM separa a propósito, en un compromiso de pago, la **persona pagadora**
(obligatoria: la del IBAN y el mandato) de la **persona destinataria** (opcional:
quien se beneficia). Su documentación pone justo nuestro caso: *«en el ámbito de
la infancia, los adultos realizan el pago de una actividad en la que participa un
menor»*, y rellenar ambas hace que el compromiso salga **en las dos fichas**.

En el código son dos relaciones distintas, y ya se usaban bien:

| Relación | Quién es |
|---|---|
| `stic_payment_commitments_contacts` | Quien **paga** (titular) |
| `stic_payment_commitments_contacts_1` | Quien **recibe** (destinatario) |

**Se ve en las dos fichas, completo.** Se probó a esconder los datos bancarios en
la ficha del participante y se descartó: obligaba a mirar el dinero en la ficha
del adulto y todo lo demás en la del niño —un incordio a diario— y, con padres
separados, el problema real no es que uno vea la cuenta del otro (el IBAN ya sale
enmascarado a cuatro cifras **para todo el mundo**, en cualquier pantalla) sino
que cualquiera de los dos pueda saber **cómo se pagó** algo y pagarlo si hace
falta.

Lo único que cambia en la ficha del participante es que se **añade** un dato:
«Lo paga: Marta Mesado» (`sticpa_commitment_lo_paga_otra_persona()`). Un dato
más, nunca uno menos.

Por eso Pagos y Compromisos **sí** están en el menú de un familiar que solo es
familiar: ese dinero sale de su cuenta.

### 6.6 Los participantes

`sticpa_load_family_participants($objSCP)` es la única consulta, cacheada en
`scp_available_profiles` para toda la sesión. Es un 1+N inevitable con esta API
(una llamada para las relaciones y otra por relación), así que se paga una vez.
Mientras la parte de relaciones familiares de Sinergia no esté montada, se
pueden inyectar con el filtro `sticpa_familia_participants` o previsualizar con
`?familia_demo=1`.

Cambiar de participante es reescribir `scp_user_id` / `scp_user_contact_name`
(lo hace `prefix_admin_single_stic_profile_selection`), y **hay que invalidar el
rol** (`scp_role`, `scp_role_resolved`): si no, el hijo hereda el menú de su
madre.

## 7. Formularios Comunica (monitores / laicos)

Los formularios públicos de referencia viven en el repo `comunicaFormularios`
(`monitores/monitores.html`, `com-lc/laicos.html`). El área privada los replica
FUNCIONALMENTE (mismos campos, orden, tooltips y textos; la estética es la del
área privada):

- **"Mis datos"** (`single_stic_comunica_perfil.php`) = TODOS los datos
  generales: identidad (solo lectura + aviso ✱), contacto (con tooltip del
  contacto de emergencia), dirección, foto, MCM (etapa/pañuelo/nivel COM/año
  LC/talla/grupo/MCM local/"pertenezco desde"), información sanitaria (5
  campos con tooltip) y autorizaciones RGPD (con enlaces a los textos legales).
  El formulario de laicos NO pide nada más → no existe sección "Laico/a".
- **"Monitor/a"** (`single_stic_comunica_monitor.php`) = lo específico:
  trayectoria, formación (premonitores/MAT/DAT/FA con sus tooltips, congresos,
  formación académica), voluntariado, certificado de delitos sexuales (tarjetas
  Automático/Manual → campo `ajmcm_aut_del_sex_c` + subida manual) y archivos
  (MAT/DAT/otros con badge "Ya subido").
- **Exclusión deliberada**: las preguntas/foto de la Asamblea de mayo de 2026
  no se replican (el evento ya pasó).
- Catálogo completo de campos del CRM: [`docs/comunica/CAMPOS.md`](comunica/CAMPOS.md).

## 7 bis. El equipo de monitores (y por qué ves lo que ves)

`inc/stic-equipo.php` responde a tres preguntas y las responde **sin llamar al
CRM** (sale de `stic_relationship_type_c`, que ya está en sesión). Es un
requisito, no una casualidad: esto lo usa el menú, que se pinta en todas las
páginas, también las de las familias.

| Función | Qué contesta |
|---|---|
| `sticpa_equipo_papeles()` | `monitor` · `coordinacion` · `acompanamiento`, en ese orden |
| `sticpa_equipo_es_del_equipo()` | Si se abre la sección (y **no** se abre a un familiar viendo la ficha de su hijo) |
| `sticpa_equipo_secciones()` | Qué entradas la forman — **fuente única** del menú y del grupo de la home |
| `sticpa_equipo_chips_html()` | El chip que dice por qué (uno como mucho) |

Reglas que conviene no deshacer:

- **La condición del menú no se escribe a mano.** Antes era `$role ===
  'monitor'` en dos `if` distintos, y eso dejaba fuera a quien coordina sin
  llevar además la marca de monitor. Si añades una pantalla de monitores, va en
  `sticpa_equipo_secciones()` y aparece sola en el menú y en la home.
- **«Monitor/a» no lleva chip.** Un distintivo que lleva todo el mundo no
  distingue nada. El chip es para lo excepcional: coordinación y acompañamiento.
- **Un chip como mucho.** Quien coordina y acompaña ve solo «Coordinación», que
  es el acceso más amplio; dos chips no caben a 375px (siete píxeles de scroll
  horizontal, cazados con el arnés).
- **El alcance (`sticpa_pl_coord_scope_label()`) cuesta una consulta**, así que
  solo sale en la cabecera de las pantallas de coordinación, donde ya se ha
  pagado; la home se queda con el chip.
- **Sin frase de «por qué lo ves»** (`sticpa_equipo_por_que_html()`, retirada el
  24/09/2026 por decisión del propietario): el chip y la cabecera ya lo dicen.

Estilos: CSS §57 (`.stic-equipo-chip`). Arnés de render:
`tests/manual/render-equipo.php`. Tests: `tests/EquipoTest.php` (incluye el
menú de verdad, no solo la decisión).

## 8. Checklist para pantallas nuevas

1. ¿Existe un componente en §4? Úsalo tal cual.
2. Campos → motor de formularios con `help`/`hint`/`note` (no HTML a mano salvo
   necesidad real; si haces HTML, escapa con `esc_html`/`esc_attr`/`esc_url`).
3. Sección nueva → entrada en `getSticMenuElements()` (menu.php) + icono/desc
   en `sticpa_section_meta()`.
4. Textos SIEMPRE con `__('…', 'sticpa')`, en español neutro y cercano.
5. Pruébalo a 375/390px ANTES que en escritorio. Botón primario alcanzable,
   inputs de 52px, sin scroll horizontal. **Lee la §11 (Móvil) entera**: ahí
   están el lenguaje de tarjetas, la densidad, lo táctil y cómo verificar.
6. CSS nuevo → sección numerada al final de `custom-style.css`, acotado a
   `.stic-container`/`.stic-auth-shell`, tokens en vez de colores.
7. Animaciones: 150–450ms, `--ease-out`/`--ease-spring`, y nada imprescindible
   debe depender de ellas (reduced-motion las apaga).
8. Accesibilidad mínima: `label[for]`, `aria-label` en botones de solo icono,
   foco visible (`--focus-ring` en `:focus-visible`; si la regla de «elegido»
   pisa la sombra, dale su propio `:focus-visible`), tooltips usables con teclado.
9. Redirecciones en handlers: `wp_redirect(...); exit;` SIEMPRE. El `id` sobre
   el que se escribe sale de `$_SESSION`, nunca del request.
10. ¿Página nueva en `pages/`? El nombre debe cumplir `[a-z0-9_]+`
    (`sticpa_resolve_page_file` rechaza cualquier otra cosa).

### 8.1 Si tocas una pantalla que lee del CRM, mírale el coste

Cada llamada al CRM es un viaje de ida y vuelta, y el área se usa en una webview
con datos móviles. Hay dos tests que **cuentan las llamadas de cada pantalla**:

| Test | Qué mide |
|---|---|
| `tests/CosteLlamadasTest.php` | Pasar Lista y Mis Grupos |
| `tests/CosteLlamadasAreaTest.php` | La home, Eventos, Inscripciones, Pagos, Compromisos y Documentos |

Los dos imprimen el detalle por pantalla (`vendor/bin/phpunit --filter
testCosteDeCadaPantalla`) y los dos tienen **topes que fallan** si el número
sube. Si tu cambio sube uno, sube el tope **en la misma PR** y escribe al lado
por qué; lo que no vale es que suba en silencio.

Tres cosas que ya cazaron:

- **El 1+N**: una consulta que se repite es una llamada por fila. Hay una
  comprobación propia para eso y no hace falta leerse el `foreach`.
- **La caché partida en dos**: el listado de Eventos pedía la definición de
  campos dos veces con dos listas distintas —dos claves de caché, dos viajes—
  cuando la primera ya traía lo que buscaba la segunda.
- **Aquí nadie agrupa**: Pasar Lista junta sus consultas en tandas paralelas
  (`sticpa_pl_prime`); las pantallas de todo el mundo las hacen **en fila**. Está
  apuntado en un test que hoy pasa y que fallará el día que alguien lo arregle.

### 8.2 Retirar una pantalla: se archiva, no se borra

Cuando una sección deja de usarse **no se borra**: se mueve a `pages/archivo/`
(y su handler, si lo tiene, a `inc/archivo/`). El historial de git ya guarda
todo, pero una carpeta se encuentra sin saber git.

Archivar bien son cuatro cosas, y las cuatro las fija `tests/ArchivoTest.php`:

1. **Mover** la pantalla a `pages/archivo/`. Con eso ya es inalcanzable: el
   enrutador solo admite `[a-z0-9_]+` y solo mira en `pages/`.
2. **Quitar los enlaces vivos**. Es lo que peor envejece: esas tres llevaban
   años fuera del menú y seguían alcanzables desde dos botones «Volver».
3. **Desenchufar su handler**, si lo tiene. Un `admin_post_nopriv_*` que ya no
   usa nadie sigue siendo una puerta abierta.
4. **Escribir por qué, y cómo se recupera**, en el README de la carpeta.

## 9. Anti-patrones (cosas que NO se hacen)

- ❌ Colores hex nuevos fuera de los tokens (§1 para el claro, §44 para el oscuro).
- ❌ Colores dentro de un atributo `style=` (imposible de tematizar; usa una clase).
- ❌ Selectores globales sin acotar (`button {…}`, `input {…}`).
- ❌ `!important` nuevo salvo para ganar a estilos del tema WP, a Elementor o a una
  librería (documenta a cuál). Para pisar a `stic-base.css` basta con ir después.
  `tests/CssImportantTest.php` tiene un tope por hoja que solo baja.
- ❌ Librerías de UI externas (todo es CSS/JS propio y ligero).
- ❌ Texto hardcodeado sin `__()`.
- ❌ Ocultar el botón Guardar bajo el teclado móvil (la botonera es sticky, §28).
- ❌ Duplicar campos entre "Mis datos" y "Monitor/a": lo general vive en Mis datos.
- ❌ Filas "ETIQUETA: valor" para presentar un registro: usa la tarjeta de §11.2.
- ❌ Efectos de `:hover` sin `@media (hover: …)`: en móvil se quedan pegados.
- ❌ Dos bloques con degradado de marca seguidos que no se puedan cerrar (§11.4).
- ❌ Dar por buena una pantalla sin haberla capturado a 375px (§11.8).
- ❌ Usar un token que no existe. `var(--token-inventado)` no falla ruidosamente:
  la declaración entera se vuelve inválida y la propiedad cae a su valor
  inicial. Pasó con `--border-color`, que **nunca se definió**: seis reglas de
  la ficha de registro pedían un borde gris y pintaban un borde del color del
  texto. Corregido a `--gray-200` el 10/09/2026. Si añades un token, defínelo en
  §1 **y** en §44 (oscuro); si lo usas, compruébalo en el fichero.

## 10. Tema claro / oscuro

**Automático por defecto**: el área sigue la apariencia del dispositivo. Toda la
lógica de servidor vive en [`inc/stic-theme.php`](../inc/stic-theme.php) y todo
el CSS en `custom-style.css` **§44**.

### Los dos atributos

| Atributo | Valores | Qué es | Quién lo pone |
|---|---|---|---|
| `data-stic-theme` | `auto` \| `light` \| `dark` | la **preferencia** | `sticpa_theme_attr()` (contenedores) y el filtro `language_attributes` (`<html>`) |
| `data-stic-scheme` | `light` \| `dark` | el **esquema resuelto**; **es el único que mira el CSS** | PHP si la preferencia es explícita; el script inline de `<head>` (`sticpa_theme_boot_js`) si es `auto` |

### Quién decide (orden)

1. **La app MCM** si estamos en su WebView (`?app=1`): `?theme=` y luego la cookie
   `mcm_theme`. Contrato: [`comunica/CONTRATO-APP-WEBVIEW.md`](comunica/CONTRATO-APP-WEBVIEW.md).
2. **La cookie propia `sticpa_theme`**, que escribe el control *Apariencia* del
   pie del área (`.stic-appearance`, §44.j). **No** se pinta en modo app: la app
   ya tiene su selector y dos interruptores es peor que uno.
3. **El dispositivo** (`prefers-color-scheme`), resuelto en el cliente antes del
   primer pintado (sin flash) y re-resuelto si el dispositivo cambia en caliente.

Sin JavaScript, `auto` se queda en claro (el comportamiento de siempre).

### Cómo se tematiza algo nuevo

1. Usa `var(--…)` para **todos** los colores → ya funciona en oscuro.
2. Si necesitas un color que no existe como token: créalo en **§1** con su valor
   claro y dale su valor oscuro en **§44.a**.
3. Si el elemento se ancla a `<body>` (overlay, tooltip, modal, desplegable de
   Selectize), añade su clase a la lista de anfitriones de tokens de §44.a: si no,
   hereda los tokens claros del `:root`.
4. Ojo con los nombres: en oscuro `--success-dark` / `--danger-dark` /
   `--warning-dark` son el **texto CLARO** que se lee sobre el fondo profundo del
   estado. El sufijo significa "el par de texto de este estado", no "más oscuro".
5. La marca tiene dos papeles en oscuro: los **tokens** (`--primary-color`…) se
   aclaran para que el TEXTO sea legible, y los **degradados** (`--grad-brand`)
   se fijan con los hex de marca originales para que la barra de navegación y los
   botones sigan siendo los de la marca. No lo mezcles.

### Verificación

- `tests/ThemeTest.php` fija el contrato de prioridades y el saneado (el `?theme=`
  y las cookies son entrada de usuario: solo se aceptan `'light'` y `'dark'`).
- A mano, las **cuatro** combinaciones: {SO claro, SO oscuro} × {apariencia auto,
  apariencia forzada}, sobre login, home, "Mis datos", un listado, el calendario,
  el modal de borrado y el cropper. Y con `?app=1`.

## 11. Móvil: cómo se diseña aquí

> Esta es la sección que hay que leer antes de maquetar CUALQUIER pantalla nueva.
> Recoge las decisiones que ya están tomadas y en producción (planes 022, 023,
> 025 y 026) para que lo siguiente que se haga se vea de la misma familia.
>
> La regla madre: **el móvil no es una versión reducida del escritorio, es el
> caso normal.** La mayoría entra desde el móvil, desde un enlace de correo.

### 11.1 Breakpoints (usa estos, no inventes)

| Ancho | Para qué |
|-------|----------|
| `≤ 340px` | Rescate de móviles muy estrechos: lo que iba en 2 columnas pasa a 1, en horizontal |
| `≤ 640px` | **El breakpoint móvil de referencia.** Densidad, tipografías y "qué se oculta" |
| `≤ 767px` | Navegación colapsada (hamburguesa) y calendario |
| `≥ 768px` | Dos columnas en formularios y listados |
| `≥ 1024px` | Layouts con columna lateral (home con la agenda al lado, login partido) |

Cinco, y solo cinco. La escala es la misma en los formularios públicos
(ver `design.md` §5), que hasta ahora usaban otra distinta.

**Históricos que siguen vivos**, contados sobre las media queries reales de
`custom-style.css` + `pasar-lista.css`: `420, 480, 560, 561, 600, 641, 860, 900`.
El `≥ 860px` del login partido es el que más se nota: su sitio en la escala es
`≥ 1024px`. **No los migres en bloque** —cada uno pide su captura— pero si tocas
uno de esos bloques por otro motivo, súbelo de camino.

No añadas un breakpoint nuevo si uno de los cinco sirve; y si de verdad no
sirve, deja escrito al lado por qué.

**Escritorio (`≥ 1024px`): repartir el ancho, no estirar la fila.** Una lista
de lado a lado a 1.280 px deja el estado de cada fila a un metro de su nombre.
Los patrones que ya hay, para no inventar otro (plan 042, COO-5; CSS al final
de `pasar-lista.css`):

- **Columna lateral**: lo principal a la izquierda y lo que se consulta a la
  derecha, `grid-template-columns: minmax(0, 1fr) 340px`. La portada
  (`.stic-home-layout`, la agenda) y la ficha del monitor (`.pl-mon-layout`,
  el papeleo). La columna de la derecha va DESPUÉS en el HTML: el móvil y el
  lector de pantalla leen en el orden de siempre.
- **Una columna por etapa**: `.pl-etapas` > `.pl-etapa-col` (título + lista),
  `repeat(auto-fit, minmax(18rem, 1fr))`. El Resumen de grupos y «Tu equipo»
  de Coordinación. Con una sola etapa, son sus filas las que se reparten, cada
  una en su tarjeta.
- **Filas de navegación en una fila**: `.pl-list--nav` pasa a tres celdas con
  filete vertical.

Debajo de 1024 no cambia nada: compruébalo midiendo las cajas a 375 y 768
antes y después, no a ojo.

### 11.2 UN solo lenguaje para "un registro" (la tarjeta)

Todo lo que sea un registro — un evento, una inscripción, una sesión, un
documento — se pinta **igual**, venga de la ficha común
(`sticpa_record_*`, `inc/stic-record-view.php`) o de un listado propio
(`sticpa_events_list_html`, `inc/stic-events.php`):

```
┌──────────────────────────────────────────┐
│ ┌────┐  Nombre del registro              │  ← cabecera
│ │ 12 │  📅 del 1 al 10 de julio de 2026  │
│ │SEP │  📍 Lugar (si lo hay)             │
│ └────┘  [CHIP DE ESTADO]                 │
│ ─────────────────────────────────────────│
│ [ Secundaria ]      [ ACCIÓN PRINCIPAL ] │  ← barra de acciones
└──────────────────────────────────────────┘
```

Reglas:
- **Cápsula de fecha** (día grande + mes) a la izquierda. En listados genéricos
  se activa declarando `$listSettings['cardDate'] = '<columna>'`; si no se
  declara, la tarjeta se pinta sin ella y no se rompe nada.
- **Fechas en lenguaje humano**, nunca `01/07/2026 – 01/07/2026`. Un evento de
  un día dice "5 de mayo de 2026"; uno del mismo mes, "del 1 al 10 de julio de
  2026" (ver `sticpa_record_date_line()`).
- **El estado es un chip** (`.stic-rec-chip`), no una fila "ESTADO: valor".
- **La barra de acciones va al pie**, separada por una línea y sobre
  `--surface-2`. La **primera** acción es la principal (`--primary`, degradado
  de marca); las demás, `--ghost`. Nunca dos botones de marca en la misma fila.
- En la rejilla de 2 columnas de escritorio las tarjetas se estiran a la misma
  altura: la zona de contenido lleva `flex: 1` (o la barra `margin-top: auto`)
  para que los botones queden abajo y no a media altura.

Clases: `.stic-ev-*` (renderizador de eventos) y `.stic-cell-*` / `.stic-rowbtn`
(genérico). Comparten aspecto a propósito; si tocas uno, mira el otro.

### 11.3 Densidad: qué se cae en móvil

- **Descripciones y textos de CTA se ocultan** cuando la tarjeta entera ya es el
  enlace (las tarjetas de la home muestran solo icono + nombre; en la selección
  de participante el CTA se queda en la flecha). No es "esconder", es que en 2
  columnas de 180px la descripción no cabe y el destino ya lo dice el nombre.
- **Nada de rejillas de una sola columna con tarjetas altas.** La home usa
  2 columnas tipo "iconos de app": 6 accesos a la vista sin scroll.
- Lo que decida "cuántos caben en pantalla" manda sobre lo bonito.

### 11.4 Bloques de marca repetidos: que se puedan cerrar

Dos degradados de marca seguidos (barra de identidad + tarjeta de bienvenida)
se comen media pantalla de móvil y repiten el nombre dos veces. Pero **la
bienvenida con tu nombre gusta y da carácter**: el problema no es la tarjeta,
es verla SIEMPRE.

La solución que usa la home (§51 del CSS): la tarjeta se queda como está y se
le añade un **cierre con memoria**. Al cerrarla se guarda la fecha en
`localStorage` y no vuelve hasta pasado un mes.

Si repites este patrón, tres reglas:
1. **Resuélvelo antes del primer pintado.** Un mini script inline en `<head>`
   (ver `sticpa_welcome_boot_js` en `inc/stic-theme.php`) marca `<html>` con una
   clase y el CSS esconde el bloque. Si lo hace el JS del final, el usuario ve
   la tarjeta aparecer y desaparecer, que es peor que dejarla siempre.
2. **Sin JavaScript se ve.** El servidor siempre pinta el bloque; esconderlo es
   una mejora progresiva, nunca un requisito.
3. **Quítalo del DOM al cerrar** (tras la animación) para que no deje hueco.

Primero pregúntate si el bloque aporta algo: si no, no lo pintes. Esto es para
lo que **sí** aporta pero cansa a diario.

### 11.5 Táctil, no hover

- Los efectos de `:hover` (elevación, giro de iconos) van dentro de
  `@media (hover: hover)`. Sin esto el navegador los simula al tocar y **se
  quedan pegados** hasta que tocas en otro sitio. No se «anulan» en
  `@media (hover: none)`: el parche nunca vuelve exacto al reposo. Lo comprueba
  `TokensCssTest` en las tres hojas (plan 042, A11Y-2).
- La excepción es el tema: Astra pinta `a:hover, a:focus { color: … }` sin
  `@media`, y un enlace con su color en una clase suelta pierde (0,1,0 contra
  0,1,1). En táctil lo devuelven al reposo `@media (hover: none)` de
  `stic-base.css` (los enlaces azules), custom-style §67 y el final de
  `pasar-lista.css`. Si cambias el color de uno de esos enlaces, cámbialo allí.
- El feedback real en táctil es `:active` (`transform: scale(0.97-0.98)`).
- `-webkit-tap-highlight-color: transparent` en todo lo pulsable (el recuadro
  gris del navegador se come el diseño).
- Objetivo táctil: **42px mínimo** en botones de fila, **44px+** en acciones
  principales, inputs a 52px.

### 11.6 Textos

Cortos, claros y cercanos — y en móvil, más cortos todavía:
- ✅ "Enviarme el enlace" · ❌ "Enviar enlace de acceso"
- ✅ "Tu espacio personal. Elige una sección para empezar."
- ✅ "Sin contraseñas ni líos"
- Saludo por hora del día (`sticpa_greeting()`) antes que un "Bienvenido" plano.
- No repitas en el subtítulo lo que ya dice el título.
- Género: evita "Bienvenido/a" cuando puedas reformular; si hay que resolverlo,
  se infiere (ver `sticpa_guess_self_label()`), con "mismo" como recurso neutro
  ante la duda.

### 11.7 Movimiento (sin pagarlo caro)

- Solo `transform` y `opacity`. **Nada de `blur` nuevo** ni de animar `top`,
  `width` o `background-position`: son las operaciones caras en GPU de móvil
  (el plan 020 lo midió sobre el login).
- Entradas escalonadas con `animation-delay` (40–60ms entre elementos), 150–450ms.
- Si un elemento nace con `opacity: 0` y se revela con una animación, **acuérdate
  del bloque `prefers-reduced-motion`**: sin animación se queda invisible.

### 11.8 Cómo verificar (obligatorio antes de dar algo por hecho)

No hay entorno de pruebas con WordPress, así que la verificación es **render
offline con Chromium** (ya instalado, `/opt/pw-browsers/chromium-*`):

1. Monta un HTML que cargue `css/custom-style.css` y reproduzca el marcado real
   (si es PHP, se puede stubear `__()`, `esc_html()`, `get_option()`… y llamar a
   la función que genera el HTML).
2. Captura al menos **375px** (iPhone SE, el caso duro), **390px** y un ancho de
   escritorio.
3. Míralas. Un cambio de CSS no está terminado hasta que lo has visto.
4. Si algo no cuadra, **mide en el navegador** (`getBoundingClientRect`,
   `getComputedStyle`) en vez de adivinar la especificidad: en este CSS hay
   `!important` portantes y reglas antiguas que ganan por número de elementos
   (ver §52 vs §50 en el login).

**Contra el SITIO REAL (cuando el render offline no basta).** El área privada
vive dentro de un WordPress con Astra + Elementor, y ahí pasan cosas que el
mock no reproduce. La página de login es pública, así que se puede auditar sin
credenciales:

```bash
curl -sSL https://comunica.movimientoconsolacion.com/aptest -o page.html
# descargar cada <link rel=stylesheet>, reescribir los href a rutas locales
python3 -m http.server 8899      # ¡por HTTP! con file:// el navegador
                                 # bloquea document.styleSheets[].cssRules
```
Sirviéndolo por HTTP puedes recorrer `document.styleSheets` y preguntar
`el.matches(regla.selectorText)` para saber **exactamente qué regla y de qué
archivo** está ganando. Es la diferencia entre arreglarlo y probar cosas.

**Astra fija `height: 40px` a los `input` y a los `<select>`** (su CSS en
línea). Con el relleno del área el texto no cabe y sale cortado por abajo; en los
desplegables se ve enseguida. Lo neutraliza `height: auto` en `custom-style.css`
§10, con `:where()` para no subir la especificidad: un componente que fije su
altura con una clase sigue mandando. Solo fuera de `.stic-form`, que ya tiene su
`min-height` (30/09/2026).

### 11.9 La trampa de `.stic-form`

La tarjeta de login lleva las clases `stic-login-form` **y `stic-form`**. Y
`stic-base.css` estila los campos así:

```css
.stic-form ul      { display: block; width: 100%; }
.stic-form li      { display: block; width: 100%; padding-bottom: 1rem; }
.stic-form li span { display: block; width: 100%; }
```

Esas reglas **alcanzan a cualquier `ul`/`li`/`span` que metas dentro de la
tarjeta**, aunque no sea un campo. Y `.stic-form li span` (1 clase + 2
elementos) le gana a una clase suelta como `.stic-auth-perk-ico`: el icono se
estiraba a todo el ancho y el texto se salía del panel por debajo del
formulario (pasó de verdad, en producción).

**Regla:** si metes marcado que no sea un campo dentro de un `.stic-form`,
cuélgalo de un contenedor propio y **prefija todos los selectores con él**
(`.stic-auth-aside .stic-auth-perk-ico`, no `.stic-auth-perk-ico`). Dos clases
ganan a una clase + elementos, y te ahorras el `!important`.
