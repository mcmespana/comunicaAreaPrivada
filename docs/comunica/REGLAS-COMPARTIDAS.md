# Reglas escritas en varios repositorios

El área privada (PHP), el middleware (TypeScript), Comunica Tools (TypeScript) y los formularios de la web (PHP y JS)
deciden a veces lo mismo, cada uno con su código. Para que no se separen, **todos pasan los mismos casos** (25/12/2026).

## Cómo funciona

Los casos son ficheros JSON y **el original está aquí, en [`tests/reglas/`](../../tests/reglas/)**. Este repo es público, así
que solo llevan datos inventados y claves del CRM: nunca una persona.

| Repo | Copia | Test |
|---|---|---|
| comunicaAreaPrivada | `tests/reglas/` (**original**) | `tests/ReglasCompartidasTest.php` |
| comunicaMiddleware | `test/reglas/` | `test/reglas-compartidas.test.ts` |
| comunicaTools | `src/domain/reglas/` | `api/reglas-compartidas.test.ts` |
| comunicaFormularios | `participantes/pruebas/reglas/` | `participantes/pruebas/reglas.test.php` y `.test.js` |

Avisan de dos cosas: que un repo ha cambiado su versión de la regla (falla un caso) y que una copia de los casos se ha
quedado atrás (falla «iguales que los originales»). Lo segundo se mira cuando los repos están uno al lado del otro, como en
una sesión de trabajo, y en el CI del middleware, que baja el original. En Comunica Tools y en los formularios los tests
**no** corren solos antes de publicar (decisión del propietario): hay que lanzarlos.

## Cambiar una regla

1. Cambia el caso en `tests/reglas/` y el PHP de aquí, hasta que pase `composer test`.
2. Copia el fichero a los repos que lo llevan: `cp tests/reglas/reglas.json ../comunicaMiddleware/test/reglas/`…
3. Cambia el código de cada uno hasta que pase su test.
4. Fusiona **primero esta PR**: el middleware se compara con lo que haya en `main`.

`cuerpo-eventos.json` no se escribe a mano: lo genera el PHP con `comunicaTools:scripts/cuerpo-paridad.php`.

## Las reglas y dónde están

El original de cada una es el del área privada, salvo que se diga otra cosa.

| Regla | Área privada (`inc/`) | Middleware (`src/`) | Comunica Tools (`src/domain/`) | Formularios |
|---|---|---|---|---|
| Delegaciones: clave, nombre y usuario del CRM | `sticpa_ext_mcms()` | `crm/delegations.ts` | `delegations.ts` | `$MCM_LOCAL_USUARIOS` (`crm_proxy.php`) y `formularios_motor/base/*.json` |
| Ámbito de un evento y delegaciones invitadas | `stic-event-audience.php` | `app/profile-events.ts` | `events.ts` y `NATIONAL_SQL` (`api/_lib/reads-sql.ts`) | |
| A quién va dirigido (papel y curso) | `stic-event-audience.php` | `app/profile-events.ts` | | |
| Monitor solo de grupos que no pasan lista, o solo en otra delegación | `sticpa_pl_monitor_fuera_de_pasar_lista()` | `authz/principal.ts` | | |
| Inscripciones que ya no cuentan | `sticpa_registration_inactive_statuses()` | `app/reg-status.ts` | `event-table.ts` (`REG_GONE`) | |
| Inscritos que son del equipo | `sticpa_registration_is_team()` | `TEAM_PARTICIPATION` | `event-table.ts` (`MONITOR_PARTICIPATION`) | |
| Persona de fuera | `sticpa_ext_is_external()` | `crm/external.ts` | `externals.ts` | |
| Devuelto que ya se vuelve a cobrar | `sticpa_pay_replaced_ids()` | `app/recharge.ts` | `rechargeMark` (`api/_lib/fields.ts`), que escribe la marca | |
| IBAN | `sticpa_iban_is_valid()` | `app/iban.ts` | `fees.ts` | `ibanValido` e `isValidIban` (`crm_comunica_script.js`) |
| Letra del DNI y del NIE | `sticpa_ext_doc_letter_wrong()` | `app/document-id.ts` | `externals.ts` | `fwaDniValido()` |
| Importe como lo espera la API | `sticpa_crm_amount()` | `crmAmount` | `fees.ts` | `crmImporte()` (`crm_proxy.php`) |
| Cursos escolares y leerlos de un texto | `sticpa_fev_cursos()`, `sticpa_pl_curso_key_de_texto()` | `app/team.ts`, `app/people.ts` | `etapas.ts` | |
| Qué configuración de formulario vale | (solo la lista de preguntas) | | `forms.ts` | **original**: `formularios_motor/motor.php` |
| Cuerpo de la página de un evento | `eventos-cuerpo.php` | (otra salida, para la app) | `event-body.ts` | `eventos_cuerpo.php`, copia idéntica |
| La matriz de privacidad (`privacidad.json`): niveles, estándar y qué es delicado | (no decide: la aplica el middleware) | **original**: `authz/privacy.ts` | `privacy.ts` | |
| Campos que se piden al middleware | `stic-middleware.php` | `reads/vinculos.ts`, `eventos-web.ts`, `fichas-web.ts` | | |

**Una delegación nueva** va en las cuatro columnas de la primera fila y en `reglas.json`.

## Diferencias a propósito

- **Tools no mira el papel ni el curso** de un evento: ve a los inscritos, no decide quién puede apuntarse.
- **Tools reconoce además `drop_out`** como baja. No está en el desplegable del CRM. Lo mismo con
  `monitor` como papel en un evento.
- **Una fecha de fin `0000-00-00`** cuenta como vigente en el middleware y como terminada en el PHP. La API no la devuelve
  así; solo se ve en la base.
- **La vista previa** del formulario de un evento en Tools (`event-form-preview.ts`) copia los textos de
  `stic-formulario-evento.php` y no tiene test común: si cambias un texto allí, cámbialo también en Tools.
