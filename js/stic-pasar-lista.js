/**
 * PASAR LISTA — interacción de la pantalla de marcado.
 * ===========================================================================
 * Sin dependencias (ni jQuery): se carga solo en las pantallas de Pasar Lista y
 * tiene que arrancar rápido en la webview de MCM App.
 *
 * Lo que hace:
 *   · Tocar una fila cicla sin marcar → vino → no vino.
 *   · Mantener pulsado abre la hoja con los cuatro estados, con un anillo que
 *     se va llenando mientras aguantas: el gesto se VE avanzar.
 *   · La hoja se arrastra con el dedo, con muelle e interrumpible.
 *   · "Han venido todos" marca todo de golpe.
 *   · Guardar manda TODA la lista en una sola petición.
 *   · Lo marcado se guarda en el móvil y se reenvía solo si no hay cobertura.
 *
 * PRINCIPIOS DE MOVIMIENTO (los del diseño fluido de Apple, aplicados aquí):
 *   1. Respuesta al PULSAR, no al soltar. Nada espera al `click`.
 *   2. Feedback CONTINUO durante el gesto, no solo al final.
 *   3. Todo es interrumpible: la hoja se puede agarrar en pleno vuelo y se
 *      sigue desde donde está, nunca desde el valor de destino.
 *   4. Al soltar, el movimiento CONTINÚA a la velocidad del dedo. Sin costura
 *      entre arrastrar y animar.
 *   5. Solo se animan `transform` y `opacity`, que son las que no repintan.
 *
 * Diseño: docs/comunica/PASAR-LISTA.md §6.3
 */
(function () {
    'use strict';

    /* =====================================================================
     * Utilidades comunes
     * ===================================================================== */

    var REDUCED = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /**
     * Un muelle mínimo sobre requestAnimationFrame.
     *
     * Se escribe a mano en vez de traer una librería porque es la única
     * animación de la pantalla que lo necesita y son treinta líneas. Los
     * parámetros son los de Apple —amortiguación y "respuesta"— y no
     * masa/rigidez/fricción, porque son los que se pueden razonar: la
     * amortiguación decide si rebota y la respuesta, lo rápido que llega.
     *
     * Empieza SIEMPRE desde el valor actual y acepta una velocidad inicial:
     * eso es lo que permite interrumpirlo y lo que hace que al soltar el dedo
     * no se note el salto.
     */
    function spring(opts) {
        var value = opts.from;
        var velocity = opts.velocity || 0;
        var target = opts.to;
        var onUpdate = opts.onUpdate;
        var onRest = opts.onRest;

        // damping 1 = sin rebote; 0.8 = un rebote pequeño (el de los cajones).
        var damping = (opts.damping === undefined) ? 1 : opts.damping;
        var response = (opts.response === undefined) ? 0.35 : opts.response;

        // De (amortiguación, respuesta) a los coeficientes del muelle.
        var omega = (2 * Math.PI) / response;
        var zeta = damping;

        var raf = null;
        var last = null;
        var stopped = false;

        function step(now) {
            if (stopped) { return; }
            if (last === null) { last = now; }
            // Paso de tiempo acotado: si la pestaña se queda atrás, un dt enorme
            // haría explotar la integración y el elemento saltaría.
            var dt = Math.min((now - last) / 1000, 1 / 30);
            last = now;

            var distance = value - target;
            var accel = (-omega * omega * distance) - (2 * zeta * omega * velocity);
            velocity += accel * dt;
            value += velocity * dt;

            onUpdate(value);

            // Descansa cuando ya no se distingue del destino ni se mueve.
            if (Math.abs(value - target) < 0.4 && Math.abs(velocity) < 12) {
                value = target;
                onUpdate(value);
                stopped = true;
                if (onRest) { onRest(); }
                return;
            }
            raf = requestAnimationFrame(step);
        }

        raf = requestAnimationFrame(step);

        return {
            /** Redirige sin cortar: la velocidad actual se conserva. */
            retarget: function (next) { target = next; },
            /** Para y devuelve dónde estaba, para poder seguir desde ahí. */
            stop: function () {
                stopped = true;
                if (raf) { cancelAnimationFrame(raf); }
                return { value: value, velocity: velocity };
            },
            get value() { return value; },
            get velocity() { return velocity; }
        };
    }

    /**
     * Dónde acabaría algo que se suelta a esta velocidad.
     *
     * Es la proyección de inercia de iOS (decaimiento exponencial), no la
     * fórmula de libro `v²/2a`. Sirve para decidir si un empujón corto pero
     * rápido tiene que cerrar la hoja aunque el dedo apenas se haya movido:
     * se mira a dónde IBA el gesto, no dónde acabó.
     */
    function project(velocity, decelerationRate) {
        var d = decelerationRate || 0.998;
        return (velocity / 1000) * d / (1 - d);
    }

    /** Resistencia progresiva al pasarse de un borde, en vez de tope seco. */
    function rubberband(overshoot, dimension, constant) {
        var c = constant || 0.55;
        return (overshoot * dimension * c) / (dimension + c * Math.abs(overshoot));
    }

    /** Un golpecito háptico, donde exista. Nunca debe romper nada. */
    function haptic(ms) {
        if (!navigator.vibrate) { return; }
        try { navigator.vibrate(ms); } catch (e) { /* da igual */ }
    }

    /* =====================================================================
     * Persistencia local: borrador y cola de envío
     * ---------------------------------------------------------------------
     * Se pasa lista en patios y sótanos. Dos cosas distintas:
     *
     *   BORRADOR — lo marcado se guarda en el móvil a cada toque. Si la app se
     *   cierra, se recarga o se va la luz, al volver está todo. Es la que
     *   quita el miedo de "he pasado lista y se ha perdido".
     *
     *   COLA — si al guardar no hay cobertura, el envío se guarda y se reintenta
     *   al recuperar red. El monitor se va a casa con la lista puesta.
     *
     * localStorage y no IndexedDB porque son cuatro kilobytes (una sesión, doce
     * participantes) y el acceso es sincrónico, que es justo lo que quieres en
     * el manejador de un toque.
     * ===================================================================== */

    var STORE_DRAFT = 'sticpa_pl_draft_';
    var STORE_QUEUE = 'sticpa_pl_queue';
    var STORE_HINT = 'sticpa_pl_hold_seen';

    function lsGet(key) {
        try { return window.localStorage.getItem(key); } catch (e) { return null; }
    }
    function lsSet(key, value) {
        try { window.localStorage.setItem(key, value); return true; } catch (e) { return false; }
    }
    function lsDel(key) {
        try { window.localStorage.removeItem(key); } catch (e) { /* nada */ }
    }

    function readJson(key, fallback) {
        var raw = lsGet(key);
        if (!raw) { return fallback; }
        try {
            var parsed = JSON.parse(raw);
            return (parsed === null) ? fallback : parsed;
        } catch (e) {
            lsDel(key);     // basura: se tira, no se arrastra
            return fallback;
        }
    }

    /* ---- Cola de envíos pendientes -------------------------------------- */

    function queueRead() {
        var q = readJson(STORE_QUEUE, []);
        return Array.isArray(q) ? q : [];
    }

    function queuePush(entry) {
        var q = queueRead();
        // Una entrada por sesión y grupo: si se guarda dos veces sin cobertura,
        // manda la última. Reenviar las dos escribiría lo viejo encima.
        q = q.filter(function (e) {
            return !(e.session === entry.session && e.group === entry.group);
        });
        q.push(entry);
        lsSet(STORE_QUEUE, JSON.stringify(q));
    }

    function queueRemove(entry) {
        var q = queueRead().filter(function (e) {
            return !(e.session === entry.session && e.group === entry.group);
        });
        if (q.length) { lsSet(STORE_QUEUE, JSON.stringify(q)); } else { lsDel(STORE_QUEUE); }
    }

    /* Un intento fallido no se tira: se cuenta. Un nonce caducado devuelve 200
       con un aviso, así que sin contar los intentos la entrada se reenviaría
       para siempre sin que nadie se enterase. */
    function queueBumpTries(entry) {
        var q = queueRead().map(function (e) {
            if (e.session === entry.session && e.group === entry.group) {
                e.tries = (e.tries || 0) + 1;
            }
            return e;
        });
        lsSet(STORE_QUEUE, JSON.stringify(q));
    }

    var QUEUE_MAX_TRIES = 5;

    /* Hasta cuándo una entrada puede reintentarse con un nonce nuevo (revisión
       042): tres días cubren el fin de semana sin cobertura para el que existe
       ese reintento. Más vieja, la manda su propio nonce o no la manda nadie. */
    var QUEUE_FRESH_MS = 72 * 3600 * 1000;

    /** ¿Hay algo en la cola que ya no hay forma de enviar solo? */
    function queueStuck() {
        return queueRead().some(function (e) { return (e.tries || 0) >= QUEUE_MAX_TRIES; });
    }

    /**
     * Intenta enviar lo que haya en la cola.
     *
     * Va a la MISMA url y con los mismos campos que el formulario, así que el
     * servidor no distingue un reenvío de un envío normal: no hay una segunda
     * ruta de guardado que pueda quedarse desincronizada de la primera.
     */
    function queueFlush(onDone) {
        var q = queueRead();
        if (!q.length || !navigator.onLine || !window.fetch) {
            if (onDone) { onDone(0, q.length); }
            return;
        }
        var pending = q.length;
        var sent = 0;

        function post(entry, nonce) {
            var body = new URLSearchParams();
            body.set('pl_action', entry.action || 'save');
            body.set('pl_nonce', nonce || '');
            body.set('pl_marks', entry.marks || '{}');
            // Los motivos van igual que en el envío normal. Una entrada de la
            // cola de antes de que esto existiera no los trae, y entonces se
            // manda vacío: se guardan los estados y no se pierde la lista.
            body.set('pl_notes', entry.notes || '{}');
            return fetch(entry.url, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' }
            }).then(function (res) {
                // `res.ok` NO vale como prueba: un nonce caducado o un fallo del
                // CRM contestan 200 con un aviso, y la entrada se daba por
                // enviada — la lista del monitor se perdía en silencio. La
                // prueba es el atributo que el servidor pinta SOLO cuando ha
                // releído el CRM y lo ha comprobado.
                return res.ok ? res.text() : null;
            });
        }

        /* EL NONCE, FRESCO (plan 042, PL-9). Cada entrada lleva el del
           formulario del momento, que caduca a las 12-24 h: quien guardaba sin
           cobertura un sábado y volvía a abrir el lunes no enviaba nada, y a
           los cinco intentos la lista quedaba «atascada». La respuesta de un
           nonce caducado es la propia pantalla, con su formulario y un nonce
           NUEVO: se reintenta UNA vez con él.
           Ese nonce NO es «de esta sesión»: quien entra en el área no es
           usuario de WordPress, y el nonce es el mismo para todos. Lo único
           que ataba una entrada vieja era su nonce caducado, así que el
           reintento tiene límite (revisión 042): solo la entrada reciente
           (QUEUE_FRESH_MS) y no atascada. Sin él, una lista de hace semanas
           pisaba en el CRM la que se había vuelto a guardar después. */
        function freshNonce(html) {
            if (!html || html.indexOf('data-pl-nonce-expired') === -1) { return ''; }
            var m = html.match(/name="pl_nonce" value="([^"]+)"/);
            return m ? m[1] : '';
        }

        q.forEach(function (entry) {
            post(entry, entry.nonce).then(function (html) {
                var nonce = freshNonce(html);
                var retry = nonce && (entry.tries || 0) < QUEUE_MAX_TRIES
                    && entry.ts && (Date.now() - entry.ts) < QUEUE_FRESH_MS;
                return retry ? post(entry, nonce) : html;
            }).then(function (html) {
                if (html === null) { return; }
                // `data-pl-enviado`: apuntada en la cola del servidor, que la
                // sube aunque este móvil no vuelva.
                if (html.indexOf('data-pl-saved-ok') !== -1 || html.indexOf('data-pl-enviado') !== -1) {
                    queueRemove(entry);
                    // El borrador de ESA lista, no el de la pantalla abierta:
                    // antes, enviar una entrada de otro grupo se llevaba el
                    // borrador de lo que se estaba marcando (plan 042, PL-9). Y
                    // solo si no se ha tocado después de encolarla.
                    var dk = STORE_DRAFT + entry.session + '_' + entry.group;
                    var d = readJson(dk, null);
                    if (d && (d.ts || 0) <= (entry.ts || 0)) { lsDel(dk); }
                    sent++;
                } else {
                    queueBumpTries(entry);
                }
            }).catch(function () {
                /* sigue en la cola para el próximo intento */
            }).then(function () {
                pending--;
                if (pending === 0 && onDone) { onDone(sent, queueRead().length); }
            });
        });
    }

    /* El aviso de «lo que quedó en el móvil», fuera de la pantalla de marcar
       (plan 042, PL-9). En la portada y en el árbol el reenvío era mudo,
       acertara o fallara: quien cerró la app sin cobertura no sabía que tenía
       una lista sin enviar. Se pinta con nodos y `textContent`: las etiquetas
       vienen del almacenamiento del móvil y no se tratan como HTML. */
    function queueNotice(box) {
        if (!box) { return; }
        var q = queueRead();
        while (box.firstChild) { box.removeChild(box.firstChild); }
        if (!q.length) {
            box.hidden = true;
            return;
        }
        var stuck = q.some(function (e) { return (e.tries || 0) >= QUEUE_MAX_TRIES; });
        box.setAttribute('data-kind', stuck ? 'error' : 'draft');
        var title = document.createElement('p');
        title.className = 'pl-queue-title';
        title.textContent = (q.length === 1
            ? box.getAttribute('data-msg-one')
            : (box.getAttribute('data-msg-many') || '').replace('{n}', q.length)) || '';
        box.appendChild(title);
        q.forEach(function (e) {
            var a = document.createElement('a');
            a.className = 'pl-queue-item';
            a.href = e.url;
            a.textContent = (e.label || box.getAttribute('data-msg-nolabel') || '')
                + (((e.tries || 0) >= QUEUE_MAX_TRIES) ? ' · ' + (box.getAttribute('data-msg-stuck') || '') : '');
            box.appendChild(a);
        });
        box.hidden = false;
    }

    /* =====================================================================
     * Pantalla de marcado
     * ===================================================================== */

    var root = document.querySelector('[data-pl-marcar]');

    if (root) {
        initMarcar(root);
    } else {
        // Fuera de la pantalla de marcado, la cola sigue siendo asunto nuestro:
        // si el monitor vuelve a entrar con cobertura, se envía lo pendiente,
        // y lo que no se pueda enviar se DICE (plan 042, PL-9).
        var queueBox = document.querySelector('[data-pl-queue-notice]');
        var flushAndTell = function () {
            queueNotice(queueBox);
            queueFlush(function () { queueNotice(queueBox); });
        };
        if (navigator.onLine) { flushAndTell(); } else { queueNotice(queueBox); }
        window.addEventListener('online', flushAndTell);
    }

    function initMarcar(root) {
        /* El ciclo del toque simple: solo los tres frecuentes. Desde un estado
           que solo se alcanza manteniendo pulsado, el toque lleva a "vino", que
           es lo que espera quien toca una fila ya marcada de forma especial.
           Mismo orden que sticpa_pl_next_state() en PHP. */
        // En la lista de MONITORES el ciclo es verde <-> rojo y no existe el
        // "sin marcar": se asume que vienen siempre, así que el toque solo pone
        // y quita faltas. Mismo par de reglas que sticpa_pl_next_state() y
        // sticpa_pl_next_state_monitor() en PHP.
        var IS_MONITORS = root.hasAttribute('data-pl-monitores');

        function nextState(current, row) {
            // Monitor sin grupo de Pasar Lista (`data-optional`): arranca sin
            // marcar y SÍ existe el «sin marcar»: - → vino → no vino → -.
            if (IS_MONITORS && row && row.hasAttribute('data-optional')) {
                switch (current) {
                    case '': return 'yes';
                    case 'yes': return 'no_unjustified';
                    case 'no_unjustified': return '';
                    default: return 'yes';
                }
            }
            if (IS_MONITORS) {
                return (current === 'no_unjustified') ? 'yes' : 'no_unjustified';
            }
            switch (current) {
                case '': return 'yes';
                case 'yes': return 'no_unjustified';
                case 'no_unjustified': return '';
                default: return 'yes';
            }
        }

        var COUNTS = { yes: true, partial: true };
        var HOLD_MS = 500;
        var HOLD_SLOP = 10;

        var sessionId = root.getAttribute('data-session') || '';
        var groupId = root.getAttribute('data-group') || '';
        var draftKey = STORE_DRAFT + sessionId + '_' + groupId;

        var rows = Array.prototype.slice.call(root.querySelectorAll('.pl-row'));
        var saveBtn = root.querySelector('[data-pl-save]');
        var skipBtn = root.querySelector('[data-pl-skip]');
        var allBtn = root.querySelector('[data-pl-all-present]');
        var allLabel = allBtn ? allBtn.querySelector('[data-pl-all-label]') : null;
        var form = root.querySelector('[data-pl-form]');
        var marksInput = root.querySelector('[data-pl-marks]');
        var notesInput = root.querySelector('[data-pl-notes]');
        var status = root.querySelector('[data-pl-status]');
        var discardBtn = root.querySelector('[data-pl-discard]');
        var counts = {
            yes: root.querySelector('[data-pl-count-yes]'),
            no: root.querySelector('[data-pl-count-no]'),
            none: root.querySelector('[data-pl-count-none]'),
            noneWrap: root.querySelector('[data-pl-count-none-wrap]')
        };

        var dirty = false;

        /* Lo que dijo el servidor del último guardado (plan 042, PL-5): el
           aviso de la barra llega pintado («Lista guardada · …» o el fallo) y
           se queda hasta el primer toque. Con el guardado confirmado el botón
           arranca en secundario («Guardada ✓») y vuelve a principal con el
           primer cambio. */
        var serverSaid = !!(status && status.hasAttribute('data-pl-server') && !status.hidden);
        // Y cómo lo dijo, para volver a pintarlo si un corte de cobertura lo
        // tapa (revisión 042): sin esto, al volver la red se quedaba «Sin
        // cobertura» para siempre. El HTML tal cual, que lleva su icono.
        var serverKind = serverSaid ? status.getAttribute('data-kind') : '';
        var serverHtml = serverSaid ? status.innerHTML : '';
        var savedMode = root.hasAttribute('data-pl-saved-ok');
        // La lista está subiendo en el servidor (cola): la dirección donde se
        // pregunta si ya está.
        var envioUrl = root.getAttribute('data-pl-envio') || '';
        if (envioUrl) { savedMode = true; }

        /* ---- Estado en memoria ----------------------------------------- */

        function getState(row) {
            return row.getAttribute('data-state') || '';
        }

        /* Lo que se VE. En la lista de un evento se puede filtrar por curso o
           buscar por nombre, y «Están todos» solo tiene que tocar lo que el
           monitor tiene delante. Las escondidas siguen en `collect()`: sus
           marcas se guardan igual. En la lista de los sábados no se esconde
           nada, así que ahí es siempre «todas». */
        function isVisible(row) {
            // Plegado (los monitores de un evento, en su `<details>`) no es
            // «a la vista»: «Están todos» no los marca sin verlos.
            return !row.hidden && !(row.closest && (row.closest('[hidden]') || row.closest('details:not([open])')));
        }

        function collect() {
            var marks = {};
            rows.forEach(function (row) {
                var id = row.getAttribute('data-contact');
                if (id) { marks[id] = getState(row); }
            });
            return marks;
        }

        /* Los motivos van en su propio campo y no dentro de `marks`.
           A propósito: `marks` es el formato que ya está en los borradores y en
           la cola de envío de los móviles, y cambiarlo dejaría sin entender lo
           que hay guardado de antes. Un campo nuevo al lado no rompe nada, y un
           borrador viejo simplemente vuelve sin motivos. */
        function collectNotes() {
            var notes = {};
            rows.forEach(function (row) {
                var id = row.getAttribute('data-contact');
                var m = row.getAttribute('data-motive') || '';
                if (id && m !== '') { notes[id] = m; }
            });
            return notes;
        }

        /* La nota bajo el nombre, en UN sitio: la usan marcar, escribir el
           motivo y recuperar el borrador. Mismo criterio que
           sticpa_pl_row_html() en PHP. */
        function paintNote(row) {
            var note = row.querySelector('[data-pl-state-note]');
            if (!note) { return; }
            var value = getState(row);
            // Los dos estados del gesto largo se dicen con palabras bajo el
            // nombre: ver "Parcial" escrito en una fila enseña que existen.
            var label = (value === 'partial' || value === 'no_justified')
                ? (row.getAttribute('data-label-' + value) || '')
                : '';
            // El motivo, solo donde la fila lo pide (la lista de monitores), y
            // AL FINAL: la nota va en una línea, y si se corta tiene que ser el
            // motivo (entero está en la hoja), nunca el aviso rojo.
            var why = (row.hasAttribute('data-motive-note') && value !== '')
                ? (row.getAttribute('data-motive') || '').trim()
                : '';
            var warn = row.getAttribute('data-warn') || '';
            var text = [label, warn, why].filter(Boolean).join(' · ');
            note.textContent = text;
            note.hidden = (text === '');

            // El estado, para el lector de pantalla (plan 042, PL-11): los que
            // la nota no dice ya con palabras. Mismo criterio que
            // sticpa_pl_row_html() en PHP.
            var sr = row.querySelector('[data-pl-sr-state]');
            if (sr) {
                var srLabel = label ? '' : (row.getAttribute('data-label-' + (value === '' ? 'none' : value)) || '');
                sr.textContent = srLabel ? ', ' + srLabel : '';
            }
        }

        function setState(row, value, quiet) {
            if (getState(row) === value) { return; }
            row.setAttribute('data-state', value);

            // Un pellizco de escala en el círculo, en el instante del cambio: es
            // la confirmación de que el toque ha hecho algo.
            //
            // Con la API de animaciones y NO reiniciando una clase de CSS: el
            // truco de quitar la clase, leer offsetWidth y volver a ponerla
            // obliga al navegador a recalcular el diseño del documento entero,
            // y aquí pasaría en cada toque de cada fila. `animate()` hace lo
            // mismo sin tocar el diseño y solo anima `transform`.
            var mark = row.querySelector('.pl-mark');
            if (mark && !REDUCED && mark.animate) {
                try {
                    mark.animate(
                        [{ transform: 'scale(1)' }, { transform: 'scale(1.16)' }, { transform: 'scale(1)' }],
                        { duration: 260, easing: 'cubic-bezier(0.34, 1.56, 0.64, 1)' }
                    );
                } catch (e) { /* sin pellizco, pero la marca se pone igual */ }
            }

            // En monitores, volver a verde se lleva el motivo: el porqué de una
            // falta que no fue no puede quedarse escrito en un «vino».
            if (IS_MONITORS && value === 'yes') {
                row.setAttribute('data-motive', '');
            }

            paintNote(row);

            if (!quiet) {
                setDirty(true);
                saveDraft();
            }
            refresh();
        }

        function refresh() {
            var nYes = 0, nNo = 0, nNone = 0, nNoneVisible = 0, nVisible = 0;
            rows.forEach(function (row) {
                var s = getState(row);
                if (s === '') { nNone++; } else if (COUNTS[s]) { nYes++; } else { nNo++; }
                if (isVisible(row)) {
                    nVisible++;
                    if (s === '') { nNoneVisible++; }
                }
            });
            if (counts.yes) { counts.yes.textContent = nYes; }
            if (counts.no) { counts.no.textContent = nNo; }
            if (counts.none) { counts.none.textContent = nNone; }
            if (counts.noneWrap) { counts.noneWrap.hidden = (nNone === 0); }
            // La palabra acompaña al número: «1 vino», «2 vinieron» (plan 042,
            // PL-10). Antes era fija y salía «1 vinieron · 1 ausencias».
            var byKey = { yes: nYes, no: nNo };
            Array.prototype.forEach.call(root.querySelectorAll('[data-pl-word]'), function (w) {
                var n = byKey[w.getAttribute('data-pl-word')];
                var word = w.getAttribute(n === 1 ? 'data-one' : 'data-many');
                if (word) { w.textContent = word; }
            });

            // Si queda gente sin marcar, el botón lo dice en vez de callárselo.
            if (saveBtn && !saveBtn.disabled) {
                var tpl = nNone > 0
                    ? (saveBtn.getAttribute('data-label-partial') || 'Guardar ({n} sin marcar)')
                    : (saveBtn.getAttribute('data-label-full') || 'Guardar lista');
                if (savedMode && saveBtn.getAttribute('data-label-saved')) {
                    tpl = saveBtn.getAttribute(envioUrl ? 'data-label-sent' : 'data-label-saved')
                        || saveBtn.getAttribute('data-label-saved');
                }
                saveBtn.textContent = tpl.replace('{n}', nNone);
                saveBtn.classList.toggle('is-saved', savedMode);
            }

            // «Han venido todos» habla de lo que va a hacer: sin ninguna
            // marca, todos; con alguna, «el resto» y cuántos; sin nadie por
            // marcar, nada que hacer (plan 042, PL-2).
            // Con un filtro puesto (lista de un evento) habla de lo que se ve.
            if (allBtn && allLabel) {
                var marked = nVisible - nNoneVisible;
                var tplAll = (marked === 0)
                    ? (allBtn.getAttribute('data-label-all') || '')
                    : (allBtn.getAttribute('data-label-rest') || '');
                if (tplAll) { allLabel.textContent = tplAll.replace('{n}', nNoneVisible); }
                allBtn.disabled = (nNoneVisible === 0);
            }

            // «Sin registro» confirma SIEMPRE, y con marcas en pantalla avisa
            // de lo que se pierde: con «sin registro» no se escribe ninguna
            // asistencia (plan 042, PL-1).
            if (skipBtn) {
                var key = (nYes + nNo > 0) ? 'data-confirm-marks' : 'data-confirm-empty';
                var msg = skipBtn.getAttribute(key);
                if (msg) { skipBtn.setAttribute('data-pl-confirm', msg); }
            }
        }

        /* ---- Borrador --------------------------------------------------- */

        /* Lo que hay en el CRM al abrir la página. Va con el borrador como su
           PUNTO DE PARTIDA (`base`): al volver se sabe qué marcas puso esta
           persona y cuáles solo eran lo que había entonces. Sin él, un borrador
           olvidado tapaba la lista entera que otra persona guardó después
           (24/12/2026). Mismo criterio que utils/comunica/rollDraftState.ts de
           la MCM App. */
        var serverMarks = collect();
        var serverNotes = collectNotes();
        var othersChanged = false;
        var fromDraft = false;      // lo de la pantalla viene de otra vez

        function saveDraft() {
            if (!sessionId || !groupId) { return; }
            lsSet(draftKey, JSON.stringify({
                marks: collect(),
                notes: collectNotes(),
                base: { marks: serverMarks, notes: serverNotes },
                ts: Date.now()
            }));
        }

        function restoreDraft() {
            if (!sessionId || !groupId) { return; }
            var draft = readJson(draftKey, null);
            if (!draft || !draft.marks) { return; }

            var notes = draft.notes || {};
            // Los borradores de antes no traen `base`: se recuperan enteros.
            var base = (draft.base && draft.base.marks) ? draft.base : null;
            var baseNotes = (base && base.notes) || {};
            var changed = 0;
            rows.forEach(function (row) {
                var id = row.getAttribute('data-contact');
                if (!id || !(id in draft.marks)) { return; }
                var mine = draft.marks[id];
                var why = notes[id] || '';
                var now = serverMarks[id];
                var nowWhy = serverNotes[id] || '';
                if (base) {
                    // Quien no estaba en la lista de partida no es un cambio suyo.
                    if (!(id in base.marks)) { return; }
                    var was = base.marks[id];
                    var wasWhy = baseNotes[id] || '';
                    if ((now !== was || nowWhy !== wasWhy) && (now !== mine || nowWhy !== why)) {
                        othersChanged = true;
                    }
                    // Sin tocar: manda lo que haya ahora en el CRM.
                    if (mine === was && why === wasWhy) { return; }
                }
                // El motivo se restaura ANTES del estado: setState() repinta la
                // nota bajo el nombre, y si el motivo llega después se queda sin
                // pintar hasta el siguiente toque.
                if (base || id in notes) {
                    if (nowWhy !== why) { changed++; }
                    row.setAttribute('data-motive', why);
                }
                if (mine !== now) {
                    setState(row, mine, true);
                    changed++;
                }
                paintNote(row);
            });

            // Nada suyo que no esté ya en el CRM: el borrador sobra.
            if (changed === 0) {
                lsDel(draftKey);
                return;
            }
            if (changed > 0) {
                // Sin guardar, sí, pero el aviso que toca es el del borrador:
                // dice lo mismo Y de dónde salen esas marcas. Salvo si el
                // servidor acaba de decir que el guardado ha fallado: ese aviso
                // es la noticia, y ya dice que las marcas siguen aquí.
                dirty = true;
                fromDraft = true;
                savedMode = false;
                if (!serverSaid) {
                    say('draft', draftText());
                }
                showDiscard();
            }
        }

        function draftText() {
            return (othersChanged && discardBtn && discardBtn.getAttribute('data-msg-changed'))
                || root.getAttribute('data-msg-draft') || '';
        }

        /* «Descartar mis cambios»: solo mientras los haya. Tira el borrador (y
           lo que quedara en la cola de ESTA lista) y vuelve a pedir la página,
           que trae la última versión. */
        function showDiscard() {
            if (discardBtn) { discardBtn.hidden = !dirty; }
        }
        if (discardBtn) {
            discardBtn.addEventListener('click', function () {
                if (!window.confirm(discardBtn.getAttribute('data-msg-confirm') || '')) { return; }
                dirty = false;      // que salir no pregunte
                lsDel(draftKey);
                queueRemove({ session: sessionId, group: groupId });
                // Navegar a la misma dirección y no `reload()`: tras un guardado
                // la página es la respuesta de un POST y recargar lo reenviaría.
                window.location.replace(window.location.href.split('#')[0]);
            });
        }

        /** El aviso de estado de la barra: una línea, un motivo. */
        function say(kind, text) {
            if (!status || !text) { return; }
            status.textContent = text;
            status.setAttribute('data-kind', kind);
            status.hidden = false;
        }
        function hush() {
            if (status) { status.hidden = true; }
        }

        /** Marcar o desmarcar «hay cambios que solo están en este móvil».
         *
         * ANTES NO SE DECÍA NADA. Se marcaba a diez chavales, la pantalla se
         * quedaba igual, y lo único que avisaba era el diálogo del navegador AL
         * SALIR — o sea, cuando ya te ibas. Quien cerraba la app sin más creía
         * que estaba guardado.
         *
         * El aviso tiene que distinguirse MUCHO del verde de «guardado en el
         * CRM»: uno es una promesa y el otro un hecho. Va en ámbar, con un
         * punto que late, y justo encima del botón de Guardar, que es donde
         * está mirando quien acaba de marcar.
         *
         * Sin cobertura manda el aviso de cobertura: ahí «solo en tu móvil» es
         * cierto pero no es la noticia, y dos avisos discutiendo en la misma
         * línea no los lee nadie.
         */
        function setDirty(value) {
            dirty = !!value;
            fromDraft = false;
            showDiscard();
            if (dirty && (savedMode || serverSaid)) {
                // El primer cambio después de guardar: el botón vuelve a ser
                // la acción y el aviso del servidor deja paso al de ahora.
                savedMode = false;
                serverSaid = false;
                refresh();
            }
            if (!status) { return; }
            if (!dirty) {
                if (status.getAttribute('data-kind') === 'dirty') { hush(); }
                return;
            }
            if (!navigator.onLine || queueRead().length > 0) { return; }
            say('dirty', root.getAttribute('data-msg-dirty') || '');
        }

        /* ---- Toque y gesto largo --------------------------------------- */

        /* El gesto largo en web: `pointerdown` arranca un temporizador y lo
           cancelan soltar, salirse o mover el dedo más de unos píxeles (para no
           confundirlo con un scroll). Mientras corre, un anillo se va llenando
           alrededor del círculo: el gesto se ve avanzar, que es la diferencia
           entre "no sabía que se podía" y "ya sé cómo". Si el temporizador
           llega, el `click` que viene detrás se ignora.
           El `contextmenu` se anula porque en Android el pulsado largo abre el
           menú del navegador y se lleva el gesto. */
        function clearSelection() {
            var sel = window.getSelection ? window.getSelection() : null;
            if (sel && sel.removeAllRanges) { sel.removeAllRanges(); }
        }

        rows.forEach(function (row) {
            var timer = null;
            var startX = 0, startY = 0;
            var consumed = false;

            function cancelHold() {
                if (timer) { clearTimeout(timer); timer = null; }
                row.classList.remove('is-holding');
                document.documentElement.classList.remove('pl-holding');
            }

            row.addEventListener('pointerdown', function (ev) {
                if (ev.button && ev.button !== 0) { return; }
                consumed = false;
                startX = ev.clientX;
                startY = ev.clientY;
                row.classList.add('is-holding');
                // Mientras dura el gesto, nada de la página se puede seleccionar:
                // en iOS el pulsado largo selecciona texto justo cuando llega el
                // nuestro, y se quedaba con el gesto (26/09/2026).
                document.documentElement.classList.add('pl-holding');
                timer = setTimeout(function () {
                    timer = null;
                    consumed = true;
                    row.classList.remove('is-holding');
                    document.documentElement.classList.remove('pl-holding');
                    clearSelection();
                    openSheet(row);
                }, HOLD_MS);
            });

            row.addEventListener('pointermove', function (ev) {
                if (!timer) { return; }
                if (Math.abs(ev.clientX - startX) > HOLD_SLOP || Math.abs(ev.clientY - startY) > HOLD_SLOP) {
                    cancelHold();
                }
            });

            // Y si el navegador intenta empezar una selección desde la fila, no.
            row.addEventListener('selectstart', function (ev) { ev.preventDefault(); });

            row.addEventListener('pointerup', cancelHold);
            row.addEventListener('pointercancel', function () { cancelHold(); consumed = true; });
            row.addEventListener('pointerleave', cancelHold);

            // En escritorio, el clic derecho abre la misma hoja.
            row.addEventListener('contextmenu', function (ev) {
                ev.preventDefault();
                cancelHold();
                consumed = true;
                openSheet(row);
            });

            row.addEventListener('click', function (ev) {
                if (ev.target.closest && ev.target.closest('[data-pl-detail]')) {
                    return;     // la flecha abre la ficha, no marca
                }
                if (consumed) {
                    consumed = false;
                    return;
                }
                setState(row, nextState(getState(row), row));
            });

            // Teclado: espacio y enter ciclan; la tecla de menú abre los cuatro.
            row.addEventListener('keydown', function (ev) {
                if (ev.key === ' ' || ev.key === 'Enter') {
                    ev.preventDefault();
                    setState(row, nextState(getState(row), row));
                } else if (ev.key === 'ContextMenu' || (ev.shiftKey && ev.key === 'F10')) {
                    ev.preventDefault();
                    openSheet(row);
                }
            });
        });

        /* ---- Lista de un evento: buscar y filtrar por curso ------------
           En la puerta del autobús: «¿y Lucía?» o «a ver los de 1.º de ESO».
           Todo en el navegador, sobre lo ya pintado. Se esconde con `hidden`
           (no se quita): lo marcado sigue contando y se guarda igual. */
        if (root.hasAttribute('data-pl-evento')) {
            var evBuscar = root.querySelector('[data-pl-ev-buscar]');
            var evVacio = root.querySelector('[data-pl-ev-vacio]');
            var evChips = Array.prototype.slice.call(root.querySelectorAll('[data-pl-ev-curso].pl-evchip'));
            var evItems = Array.prototype.slice.call(root.querySelectorAll('[data-pl-ev-list] > [data-pl-ev-curso]'));
            var evCurso = '';
            // Un chip que llega ya apretado (venir de «Pasar lista de este
            // grupo» en la vista de grupos de actividad): se empieza filtrado.
            evChips.forEach(function (c) {
                if (c.getAttribute('aria-pressed') === 'true') {
                    evCurso = c.getAttribute('data-pl-ev-curso') || '';
                }
            });
            var evNorm = function (str) {
                str = String(str || '').toLowerCase();
                if (str.normalize) {
                    str = str.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
                }
                return str.replace(/\s+/g, ' ').trim();
            };
            var evHay = evItems.map(function (el) {
                return evNorm(el.getAttribute('data-pl-ev-hay') || el.textContent);
            });

            var evApply = function () {
                var q = evBuscar ? evNorm(evBuscar.value) : '';
                var shown = 0;
                evItems.forEach(function (el, i) {
                    var ok = (evCurso === '' || el.getAttribute('data-pl-ev-curso') === evCurso)
                        && (q === '' || evHay[i].indexOf(q) !== -1);
                    el.hidden = !ok;
                    if (ok) { shown++; }
                });
                // Los cursos (y «No van») sin nadie a la vista, fuera; y su
                // número dice cuántos se ven.
                var evCount = function (box, n) {
                    var c = box.querySelector('[data-pl-ev-n]');
                    if (c) { c.textContent = n; }
                };
                Array.prototype.forEach.call(root.querySelectorAll('[data-pl-ev-list]'), function (list) {
                    var n = list.querySelectorAll('[data-pl-ev-curso]:not([hidden])').length;
                    list.hidden = (n === 0);
                    var title = list.previousElementSibling;
                    if (title && title.hasAttribute('data-pl-ev-sec')) {
                        title.hidden = (n === 0);
                        evCount(title, n);
                    }
                });
                // Y las etapas (MIC, COM…), que llevan dentro sus cursos.
                Array.prototype.forEach.call(root.querySelectorAll('[data-pl-ev-etapa]'), function (box) {
                    var n = box.querySelectorAll('[data-pl-ev-list] > [data-pl-ev-curso]:not([hidden])').length;
                    box.hidden = (n === 0);
                    evCount(box, n);
                });
                // Buscando, lo plegado que tenga a alguien se abre: «¿y Marta?»
                // tiene que encontrarla aunque sea monitora.
                if (q !== '') {
                    Array.prototype.forEach.call(root.querySelectorAll('details[data-pl-ev-etapa]'), function (d) {
                        if (!d.hidden) { d.open = true; }
                    });
                }
                if (evVacio) { evVacio.hidden = (shown > 0); }
                refresh();
            };
            // Abrir o cerrar el pliegue cambia lo que está «a la vista».
            Array.prototype.forEach.call(root.querySelectorAll('details[data-pl-ev-etapa]'), function (d) {
                d.addEventListener('toggle', refresh);
            });

            /* Tocar un chip con la lista ya bajada vuelve ARRIBA DE LA LISTA
               (a «Están todos», justo bajo los chips, que van pegados): el
               curso elegido empieza ahí, no donde estaba el dedo. Si la lista
               ya se ve desde arriba, no se mueve nada. */
            var evChipsBar = root.querySelector('[data-pl-ev-chips]');
            var evToTop = function () {
                var anchor = allBtn || root.querySelector('[data-pl-ev-list]');
                if (!anchor || !evChipsBar || !anchor.getBoundingClientRect) { return; }
                var now = window.pageYOffset || document.documentElement.scrollTop || 0;
                var y = anchor.getBoundingClientRect().top + now - evChipsBar.getBoundingClientRect().height - 8;
                if (now <= y) { return; }
                try {
                    window.scrollTo({ top: Math.max(0, y), behavior: REDUCED ? 'auto' : 'smooth' });
                } catch (e) {
                    window.scrollTo(0, Math.max(0, y));
                }
            };

            evChips.forEach(function (chip) {
                chip.addEventListener('click', function () {
                    var k = chip.getAttribute('data-pl-ev-curso') || '';
                    evCurso = (k === evCurso) ? '' : k;
                    evChips.forEach(function (c) {
                        c.setAttribute('aria-pressed', ((c.getAttribute('data-pl-ev-curso') || '') === evCurso) ? 'true' : 'false');
                    });
                    evApply();
                    // El chip de Monitores abre su pliegue: si no, no se ve a nadie.
                    if (evCurso === 'monitor') {
                        Array.prototype.forEach.call(root.querySelectorAll('details[data-pl-ev-etapa]'), function (d) {
                            d.open = true;
                        });
                    }
                    evToTop();
                    haptic(8);
                });
            });
            if (evBuscar) {
                evBuscar.addEventListener('input', evApply);
                // El buscador vive DENTRO del formulario de la lista: un Enter
                // lo enviaría y guardaría a medias. Enter solo cierra el teclado.
                evBuscar.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter') {
                        ev.preventDefault();
                        evBuscar.blur();
                    }
                });
            }
            if (evCurso !== '') {
                evApply();
            }
        }

        /* ---- "Han venido todos" ---------------------------------------- */

        if (allBtn) {
            allBtn.addEventListener('click', function () {
                // Escalonado mínimo: las filas se marcan en cascada de arriba
                // abajo. Cuesta 20 ms por fila y convierte un cambio de golpe
                // (que se lee como un parpadeo) en algo que se entiende.
                // SOLO LO QUE ESTÁ SIN MARCAR (plan 042, PL-2). Antes ponía
                // `yes` en todas las filas: quien marcaba primero las faltas y
                // luego «el resto, todos» perdía las faltas, las justificadas
                // con su motivo y las parciales, sin deshacer.
                var empty = rows.filter(function (row) { return getState(row) === '' && isVisible(row); });
                if (!empty.length) { return; }
                // Los recuentos son región viva: sin esto, la cascada le
                // encolaba al lector de pantalla un recuento por fila. Ocupada
                // mientras dura, se lee una vez, el final (revisión 042).
                var live = root.querySelector('.pl-counts');
                if (live) { live.setAttribute('aria-busy', 'true'); }
                empty.forEach(function (row, i) {
                    if (REDUCED) {
                        setState(row, 'yes', i > 0);
                        return;
                    }
                    setTimeout(function () {
                        setState(row, 'yes', i > 0);
                        if (i === empty.length - 1 && live) { live.removeAttribute('aria-busy'); }
                    }, i * 20);
                });
                if (REDUCED && live) { live.removeAttribute('aria-busy'); }
                haptic(10);
            });
        }

        /* ---- La hoja de los cuatro estados ----------------------------- */

        var sheet = document.querySelector('[data-pl-sheet]');
        var veil = document.querySelector('[data-pl-veil]');
        var motive = sheet ? sheet.querySelector('[data-pl-sheet-motive]') : null;
        var sheetRow = null;
        var sheetSpring = null;
        var sheetY = 0;             // 0 = abierta del todo; height = cerrada
        var sheetHeight = 0;
        var drag = null;

        function renderSheet(y) {
            sheetY = y;
            // Solo transform y opacity: son las dos que el navegador puede mover
            // sin repintar. Cualquier otra propiedad aquí costaría cuadros.
            sheet.style.transform = 'translate3d(0,' + y + 'px,0)';
            if (veil) {
                var p = sheetHeight > 0 ? (1 - Math.min(Math.max(y / sheetHeight, 0), 1)) : 1;
                veil.style.opacity = String(p);
            }
        }

        function springTo(to, velocity, onRest) {
            if (sheetSpring) { sheetSpring.stop(); }
            if (REDUCED) {
                renderSheet(to);
                if (onRest) { onRest(); }
                return;
            }
            sheetSpring = spring({
                from: sheetY,
                to: to,
                velocity: velocity || 0,
                // Los valores del cajón de iOS: un rebote pequeño, porque el
                // gesto que lo mueve trae inercia. Sin gesto no rebotaría.
                damping: 0.8,
                response: 0.3,
                onUpdate: renderSheet,
                onRest: onRest
            });
        }

        /* Pasa lo escrito en el campo a la fila. Se llama al elegir un estado y
           al cerrar la hoja de CUALQUIER forma —arrastrando, por el velo, con
           Escape—: escribir un motivo y cerrar arrastrando es un gesto normal, y
           perder lo escrito ahí sería la peor sorpresa de la pantalla. */
        function commitMotive() {
            if (!motive || !sheetRow) { return; }
            var value = motive.value.trim().slice(0, 255);
            if ((sheetRow.getAttribute('data-motive') || '') === value) { return; }
            sheetRow.setAttribute('data-motive', value);
            paintNote(sheetRow);
            setDirty(true);
            saveDraft();
        }

        /* Al enfocar el motivo sube el teclado y se come media pantalla. La hoja
           tiene `touch-action: none` —el arrastre vertical es nuestro— así que
           el dedo NO puede desplazarla para alcanzar el campo: hay que hacerlo
           por código. `scrollIntoView` sí funciona con touch-action puesto,
           porque eso solo se lleva los gestos, no el desplazamiento por script.
           Con un retardo pequeño porque el teclado tarda en aparecer y antes de
           que esté la ventana todavía mide lo de antes. */
        if (motive) {
            motive.addEventListener('focus', function () {
                setTimeout(function () {
                    try {
                        motive.scrollIntoView({ block: 'center', behavior: REDUCED ? 'auto' : 'smooth' });
                    } catch (e) {
                        motive.scrollIntoView(false);
                    }
                }, 250);
            });
            // Enter cierra la hoja: es lo que espera quien acaba de escribir el
            // motivo, y así no hay que buscar dónde tocar para salir. La hoja se
            // pinta FUERA del <form> de guardar a propósito, así que aquí Enter
            // no puede enviar la lista por accidente.
            motive.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') {
                    ev.preventDefault();
                    closeSheet(0);
                }
            });
        }

        function openSheet(row) {
            if (!sheet) { return; }
            sheetRow = row;

            var name = sheet.querySelector('[data-pl-sheet-name]');
            var initials = sheet.querySelector('[data-pl-sheet-initials]');
            if (name) { name.textContent = row.getAttribute('data-name') || ''; }
            if (initials) { initials.textContent = row.getAttribute('data-initials') || ''; }

            var current = getState(row);
            Array.prototype.forEach.call(sheet.querySelectorAll('.pl-opt'), function (opt) {
                opt.setAttribute('aria-checked', opt.getAttribute('data-value') === current ? 'true' : 'false');
            });

            /* La salida a la ficha: la dirección la tiene la flecha de la fila,
               que es hermana del botón. Si esa fila no la lleva (la lista de
               monitores no la pinta), el enlace no se enseña en vez de llevar
               a ninguna parte. */
            var ficha = sheet.querySelector('[data-pl-sheet-ficha]');
            if (ficha) {
                var detalle = row.parentNode && row.parentNode.querySelector
                    ? row.parentNode.querySelector('[data-pl-detail]')
                    : null;
                var href = detalle ? detalle.getAttribute('href') : '';
                if (href) {
                    ficha.setAttribute('href', href);
                    ficha.hidden = false;
                } else {
                    ficha.hidden = true;
                }
            }

            // El motivo que ya tuviera, y el estado en la hoja para que el CSS
            // sepa si el campo pinta algo (con "sin marcar" no pinta nada).
            if (motive) { motive.value = row.getAttribute('data-motive') || ''; }
            sheet.setAttribute('data-state', current);

            // La hoja tiene que estar visible para poder medirla, y la medida se
            // toma ANTES de escribir el transform: leer y escribir en el mismo
            // cuadro es lo que produce el tirón del primer fotograma.
            sheet.classList.add('is-open');
            if (veil) { veil.classList.add('is-open'); }
            sheet.setAttribute('aria-hidden', 'false');
            sheetHeight = sheet.offsetHeight || 320;

            renderSheet(sheetHeight);
            springTo(0, 0);

            // El háptico va en el mismo cuadro que el movimiento: si llega tarde,
            // se percibe como dos cosas distintas en vez de una.
            haptic(12);

            // El chip de "mantén pulsado" deja de latir en cuanto se descubre el
            // gesto: un aviso que ya no hace falta es ruido.
            lsSet(STORE_HINT, '1');
            document.body.classList.add('pl-hold-seen');
        }

        function closeSheet(velocity) {
            if (!sheet || !sheet.classList.contains('is-open')) { return; }
            commitMotive();
            // El teclado del móvil se va con la hoja: si se queda abierto tapa
            // media lista y hay que tocar fuera para quitarlo.
            if (motive) { motive.blur(); }
            springTo(sheetHeight, velocity || 0, function () {
                sheet.classList.remove('is-open');
                if (veil) { veil.classList.remove('is-open'); veil.style.opacity = ''; }
                sheet.setAttribute('aria-hidden', 'true');
                sheet.style.transform = '';
                sheetRow = null;
            });
        }

        if (sheet) {
            /* Arrastrar la hoja. Lo importante no es que se pueda cerrar de un
               gesto (eso ya lo hace el velo), es que se pueda AGARRAR mientras
               se mueve: si el muelle está corriendo y pones el dedo, se para
               donde está y sigue tu dedo desde ahí. Sin eso, la animación manda
               sobre el usuario, que es justo lo contrario de lo que queremos. */
            sheet.addEventListener('pointerdown', function (ev) {
                // Los botones de la hoja no arrastran: pulsar "Vino" es pulsar.
                // Y el campo del motivo tampoco: escribir en él es escribir, y
                // arrastrar la hoja al mover el cursor sería intolerable.
                if (ev.target.closest && ev.target.closest('button, input, label')) { return; }
                if (ev.button && ev.button !== 0) { return; }

                var live = sheetSpring ? sheetSpring.stop() : { value: sheetY, velocity: 0 };
                sheetSpring = null;
                sheet.setPointerCapture(ev.pointerId);

                drag = {
                    // El desplazamiento respecto a DONDE se ha agarrado: si se
                    // salta al centro, la ilusión se rompe en el primer píxel.
                    grabY: ev.clientY,
                    startValue: live.value,
                    history: [{ y: ev.clientY, t: performance.now() }]
                };
                sheet.classList.add('is-dragging');
            });

            sheet.addEventListener('pointermove', function (ev) {
                if (!drag) { return; }
                var raw = drag.startValue + (ev.clientY - drag.grabY);

                // Hacia arriba no hay nada: en vez de tope seco, resistencia
                // progresiva, que es cómo se comportan las cosas de verdad.
                var y = (raw < 0) ? rubberband(raw, sheetHeight) : raw;
                renderSheet(y);

                drag.history.push({ y: ev.clientY, t: performance.now() });
                if (drag.history.length > 6) { drag.history.shift(); }
            });

            function endDrag(ev) {
                if (!drag) { return; }
                sheet.classList.remove('is-dragging');
                sheet.releasePointerCapture && sheet.releasePointerCapture(ev.pointerId);

                // Velocidad de los últimos milímetros, no del gesto entero: es
                // la que tenía el dedo al soltar.
                var h = drag.history;
                var first = h[0];
                var last = h[h.length - 1];
                var dt = Math.max(last.t - first.t, 1);
                var velocity = ((last.y - first.y) / dt) * 1000;   // px/s

                drag = null;

                // A dónde IBA el gesto, no dónde ha acabado. Un empujón corto y
                // rápido cierra; un arrastre largo y lento que se queda a medias,
                // vuelve. Decidir por posición ignoraría el empujón.
                var projected = sheetY + project(velocity);
                if (projected > sheetHeight * 0.4) {
                    closeSheet(velocity);
                } else {
                    springTo(0, velocity);
                }
            }

            sheet.addEventListener('pointerup', endDrag);
            sheet.addEventListener('pointercancel', endDrag);

            Array.prototype.forEach.call(sheet.querySelectorAll('.pl-opt'), function (opt) {
                opt.addEventListener('click', function () {
                    if (sheetRow) {
                        // El motivo se recoge antes de cerrar: si se ha escrito
                        // y luego se toca un estado, no se pierde lo escrito.
                        commitMotive();
                        setState(sheetRow, opt.getAttribute('data-value') || '');
                    }
                    haptic(8);
                    closeSheet(0);
                });
            });
            var clear = sheet.querySelector('[data-pl-sheet-clear]');
            if (clear) {
                clear.addEventListener('click', function () {
                    if (sheetRow) {
                        // Quitar la marca se lleva el motivo: un motivo sin
                        // estado no significa nada y quedaría escrito a solas.
                        sheetRow.setAttribute('data-motive', '');
                        if (motive) { motive.value = ''; }
                        // En monitores no existe «sin marcar»: quitar la marca
                        // es volver al verde, que es lo que se guardaría igual.
                        // (salvo en los sin grupo de Pasar Lista, que arrancan sin marcar).
                        setState(sheetRow, (IS_MONITORS && !sheetRow.hasAttribute('data-optional')) ? 'yes' : '');
                        paintNote(sheetRow);
                    }
                    closeSheet(0);
                });
            }
        }

        if (veil) {
            veil.addEventListener('click', function () { closeSheet(0); });
        }
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { closeSheet(0); }
        });

        /* ---- Guardar --------------------------------------------------- */

        /* Toda la lista en una petición. Los estados viajan en un campo oculto
           como JSON en vez de un input por fila: así el guardado es uno, y sin
           cobertura ese mismo JSON es lo que se guarda en la cola. */
        if (form) {
            // Qué botón ha enviado el formulario. `ev.submitter` es lo correcto,
            // pero si el navegador no lo trae, sin esto "Sin registro" se
            // encolaría sin cobertura como si fuera un guardado normal.
            var lastSubmitter = null;
            var actionInput = root.querySelector('[data-pl-action]');
            var sending = false;
            form.addEventListener('click', function (ev) {
                var btn = ev.target.closest && ev.target.closest('button[type="submit"]');
                if (btn) { lastSubmitter = btn; }
            }, true);

            form.addEventListener('submit', function (ev) {
                var marks = JSON.stringify(collect());
                var notes = JSON.stringify(collectNotes());
                if (marksInput) { marksInput.value = marks; }
                if (notesInput) { notesInput.value = notes; }

                var submitter = ev.submitter || lastSubmitter;
                var action = (submitter && submitter.getAttribute('value')) || 'save';
                /* La acción, al campo oculto. Los botones la llevan en su
                   `value`, pero un botón deshabilitado NO se serializa: si se
                   deshabilita durante este mismo manejador —lo que hacíamos
                   más abajo— la orden de guardar no sale del navegador y el
                   servidor no guarda nada. Era EL bug: «pasar lista» no pasaba
                   lista desde el primer día. */
                if (actionInput) { actionInput.value = action; }

                if (!navigator.onLine) {
                    // Sin cobertura no se intenta y se falla: se guarda y se
                    // dice. El monitor se va a casa con la lista puesta.
                    ev.preventDefault();
                    var nonceEl = form.querySelector('input[name="pl_nonce"]');
                    // El borrador ANTES que la entrada: al enviarla se tira el
                    // borrador solo si no es más nuevo que ella.
                    saveDraft();
                    queuePush({
                        // La URL del formulario, si la lleva: la lista de un
                        // evento sin días en el CRM guarda ahí el día que se
                        // marcó, para que un envío tardío cree la sesión de
                        // ESE día. Sin `action`, la de la página, como antes.
                        url: form.getAttribute('action') ? form.action : window.location.href,
                        session: sessionId,
                        group: groupId,
                        // Qué lista es, para decirlo fuera de esta pantalla
                        // («C1 · sáb 15 nov»), plan 042 PL-9.
                        label: root.getAttribute('data-queue-label') || '',
                        action: action,
                        nonce: nonceEl ? nonceEl.value : '',
                        marks: marks,
                        notes: notes,
                        ts: Date.now()
                    });
                    // Ya está guardado (en el móvil), así que el aviso de salir
                    // sin guardar sería mentira: un aviso que miente enseña a
                    // ignorar todos los avisos.
                    setDirty(false);
                    say('offline', root.getAttribute('data-msg-queued') || '');
                    haptic(20);
                    return;
                }

                // Doble toque: el segundo envío no se manda (el primero ya va
                // de camino y navega).
                if (sending) {
                    ev.preventDefault();
                    return;
                }
                sending = true;

                // Con cobertura sí navega: el overlay de carga lo pone
                // js/stic-ui.js por la clase stic-loading-form del formulario.
                setDirty(false);
                // EL BORRADOR NO SE TIRA AQUÍ. Se tiraba al enviar, antes de
                // saber si el CRM lo había aceptado: si fallaba, el monitor
                // perdía las marcas y encima creía que estaban guardadas. Ahora
                // lo tira el arranque de la página siguiente, y solo si el
                // servidor confirma el guardado (`data-pl-saved-ok`).
                if (saveBtn) {
                    saveBtn.textContent = saveBtn.getAttribute('data-label-saving') || 'Guardando…';
                    // Deshabilitar SÍ, pero en el siguiente tic: el navegador
                    // construye los datos del formulario después de este
                    // manejador, y un control deshabilitado se queda fuera.
                    setTimeout(function () { saveBtn.disabled = true; }, 0);
                }
            });
        }

        // Salir con marcas sin guardar avisa. El borrador ya las protege, pero
        // el aviso es lo que evita que alguien crea que ha guardado.
        window.addEventListener('beforeunload', function (ev) {
            if (!dirty) { return; }
            ev.preventDefault();
            ev.returnValue = '';
        });

        /* ---- Cobertura ------------------------------------------------- */

        function showConnectivity() {
            if (!navigator.onLine) {
                say('offline', root.getAttribute('data-msg-offline') || '');
                return;
            }
            var pending = queueRead().length;
            if (pending > 0) {
                say('sync', root.getAttribute('data-msg-sync') || '');
                queueFlush(function (sent) {
                    // El borrador lo tira el envío, y solo el de la lista
                    // enviada (plan 042, PL-9): aquí antes se borraba el de la
                    // pantalla abierta aunque lo enviado fuera de otro grupo.
                    if (queueStuck()) {
                        // Ni con cobertura entra. Callarlo dejaría al monitor
                        // creyendo que su lista se envió sola; y con QUÉ lista
                        // es, que «lo pendiente» no dice nada.
                        var labels = queueRead().filter(function (e) {
                            return (e.tries || 0) >= QUEUE_MAX_TRIES;
                        }).map(function (e) { return e.label; }).filter(Boolean);
                        say('error', (root.getAttribute('data-msg-stuck')
                            || 'No se ha podido enviar lo que quedó pendiente. Vuelve a marcar y guardar.')
                            + (labels.length ? ' (' + labels.join(', ') + ')' : ''));
                    } else if (sent > 0) {
                        // Si lo enviado era ESTA lista, su borrador ya no está
                        // y lo de la pantalla ya está en el CRM.
                        if (!lsGet(draftKey)) { setDirty(false); }
                        say('ok', root.getAttribute('data-msg-sent') || '');
                    }
                });
            } else if (dirty && !serverSaid) {
                // Al abrir con un borrador recuperado (o al volver la red) el
                // aviso se queda: aquí se escondía y nadie lo llegaba a ver.
                if (fromDraft) {
                    say('draft', draftText());
                } else {
                    say('dirty', root.getAttribute('data-msg-dirty') || '');
                }
            } else if (serverSaid) {
                status.innerHTML = serverHtml;
                status.setAttribute('data-kind', serverKind);
                status.hidden = false;
            } else {
                hush();
            }
        }

        window.addEventListener('online', showConnectivity);
        window.addEventListener('offline', showConnectivity);

        /* ---- Arranque -------------------------------------------------- */

        if (lsGet(STORE_HINT)) { document.body.classList.add('pl-hold-seen'); }
        // El servidor ha confirmado, releyendo el CRM, que esto está guardado:
        // ahora sí se puede tirar el borrador. Va ANTES de restoreDraft() para
        // que no reviva las marcas que ya están en el CRM. Y con él, lo que
        // quedara en la cola de ESTA lista (revisión 042): es más viejo que lo
        // que se acaba de guardar, y enviarlo después lo pisaría. Va antes de
        // showConnectivity(), que es quien vacía la cola.
        if (root.hasAttribute('data-pl-saved-ok') || root.hasAttribute('data-pl-enviado')) {
            lsDel(draftKey);
            queueRemove({ session: sessionId, group: groupId });
        }
        restoreDraft();
        showConnectivity();
        refresh();
        if (envioUrl) { watchEnvio(); }

        /* ---- ¿Ha llegado ya lo que está subiendo? ----------------------- */

        /* Se pregunta unas pocas veces, cada vez más espaciado (un minuto en
           total). Si no llega, se dice que sigue solo y se deja: la pantalla
           siguiente volverá a mirar. */
        function watchEnvio() {
            if (!window.fetch) { return; }
            var waits = [2000, 4000, 8000, 15000, 30000];
            var step = 0;

            /* Lo que diga el servidor se queda en la barra hasta el primer
               toque, igual que lo que llega pintado. Con cambios sin guardar
               manda ese aviso: es lo más urgente. */
            function tell(kind, text) {
                if (dirty) { return; }
                serverSaid = true;
                serverKind = kind;
                say(kind, text);
                serverHtml = status ? status.innerHTML : '';
            }

            function again() {
                if (step >= waits.length) {
                    tell('sync', root.getAttribute('data-msg-envio-slow') || '');
                    return;
                }
                setTimeout(ask, waits[step++]);
            }

            function ask() {
                fetch(envioUrl, { credentials: 'same-origin' }).then(function (res) {
                    return res.ok ? res.json() : null;
                }).then(function (json) {
                    var data = (json && json.success) ? json.data : null;
                    if (!data || data.estado === 'cola') { again(); return; }
                    envioUrl = '';
                    if (data.estado === 'hecho') {
                        tell('ok', data.texto);
                    } else {
                        // No ha entrado: el botón vuelve a ser la acción. Las
                        // marcas siguen en pantalla y el servidor las recuerda.
                        savedMode = false;
                        tell('error', data.texto);
                    }
                    refresh();
                }).catch(function () {
                    again();
                });
            }

            again();
        }
    }

    /* =====================================================================
     * Selector de sesión: el <select> nativo navega al elegir
     * ---------------------------------------------------------------------
     * El valor de cada opción ES la URL de esa sesión, así que cambiar el
     * desplegable es ir allí. Sin JS sigue siendo un <select> dentro de la
     * página y no se pierde nada grave: se ve cuál está puesta, solo que no
     * navega. Por eso no hay un botón "ir" al lado — sería un toque más en el
     * caso normal para cubrir un caso que casi no existe en una webview.
     * ===================================================================== */

    Array.prototype.forEach.call(document.querySelectorAll('[data-pl-session-jump]'), function (sel) {
        sel.addEventListener('change', function () {
            var url = sel.value;
            if (!url) { return; }
            // El desplegable se queda en lo elegido mientras carga: volver al
            // valor anterior durante la espera se lee como "no me ha hecho caso".
            sel.disabled = true;
            window.location.href = url;
        });
    });

    /* =====================================================================
     * Ficha: el cambio de pañuelo
     * ---------------------------------------------------------------------
     * Dos toques y una confirmación. El pañuelo dice quién puede hacer qué en
     * una actividad, así que cambiarlo por un roce no puede ser posible; pero
     * tampoco puede costar entrar en el CRM, porque quien lo sabe es el monitor.
     *
     * Sin JS el formulario sigue funcionando: las opciones están en el HTML y
     * solo están ocultas, así que el peor caso es verlas todas desde el inicio.
     * ===================================================================== */

    var panuelo = document.querySelector('[data-pl-panuelo]');
    if (panuelo) {
        var opts = panuelo.querySelector('[data-pl-panuelo-opts]');
        var edit = panuelo.querySelector('[data-pl-panuelo-edit]');

        if (edit && opts) {
            edit.setAttribute('aria-expanded', 'false');
            edit.addEventListener('click', function () {
                var open = opts.hidden;
                opts.hidden = !open;
                edit.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }
    }

    /* La confirmación es de DOCUMENTO y no de cada formulario: la usan el
       pañuelo y los avisos, y dos manejadores iguales acaban siendo dos
       comportamientos distintos en cuanto alguien toca uno. */
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest && ev.target.closest('[data-pl-confirm]');
        if (!btn) { return; }
        if (!window.confirm(btn.getAttribute('data-pl-confirm'))) {
            ev.preventDefault();
        }
    });

    /* =====================================================================
     * Copiar un dato de un toque
     * ---------------------------------------------------------------------
     * El correo de un monitor se copia para pegarlo en otro sitio, y hasta
     * ahora eso era seleccionar un texto con el dedo dentro de una webview,
     * que es de las cosas más incómodas que hay en un móvil.
     *
     * El valor va en el `data-pl-copy` y NO se lee del DOM: en pantalla está
     * recortado con puntos suspensivos y se copiaría a medias.
     *
     * `navigator.clipboard` necesita contexto seguro; si no está, se cae al
     * `<textarea>` + `execCommand`, que sigue funcionando en las webviews
     * viejas. Si tampoco, no se dice que se ha copiado.
     * ===================================================================== */
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest && ev.target.closest('[data-pl-copy]');
        if (!btn) { return; }
        var text = btn.getAttribute('data-pl-copy') || '';
        if (!text) { return; }

        // Las dos etiquetas vienen del servidor en el propio botón: aquí no
        // hay puente de traducción, y una cadena en castellano metida a mano
        // en el JS se queda sin traducir para siempre.
        var etiqueta = btn.getAttribute('aria-label') || '';
        var hecho = btn.getAttribute('data-pl-copied') || etiqueta;

        var done = function () {
            btn.classList.add('is-done');
            // El acuse de recibo también en voz alta: sin esto, quien navega
            // con lector de pantalla no se entera de que ha pasado nada.
            btn.setAttribute('aria-label', hecho);
            window.setTimeout(function () {
                btn.classList.remove('is-done');
                btn.setAttribute('aria-label', etiqueta);
            }, 1600);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () { legacyCopy(text, done); });
        } else {
            legacyCopy(text, done);
        }
    });

    function legacyCopy(text, done) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        // Fuera de la vista pero enfocable: `display:none` no se puede
        // seleccionar y `execCommand` no copiaría nada.
        ta.style.position = 'fixed';
        ta.style.top = '-1000px';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        if (ok) { done(); }
    }

    /* =====================================================================
     * Ficha: poner un aviso de comportamiento
     * ---------------------------------------------------------------------
     * El formulario sale oculto y lo abre el botón, igual que el pañuelo:
     * poner un aviso no puede ser un roce. Sin JS se ve el formulario desde
     * el principio, que es el peor caso aceptable — se puede usar.
     * ===================================================================== */

    /* El alta de un seguimiento, detrás de un botón (ficha del monitor).
       Al abrir, el foco va al PRIMER campo —el desplegable del tipo—, no al
       texto: así se puede escribir la nota entera con el teclado sin volver a
       tocar la pantalla, y en móvil no salta el teclado antes de tiempo. */
    var segAdd = document.querySelector('[data-pl-seg-add]');
    var segForm = document.querySelector('[data-pl-seg-form]');
    if (segAdd && segForm) {
        segAdd.setAttribute('aria-expanded', 'false');
        segAdd.addEventListener('click', function () {
            var abrir = segForm.hidden;
            segForm.hidden = !abrir;
            segAdd.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            if (abrir) {
                var first = segForm.querySelector('[data-pl-seg-first]');
                if (first) { first.focus(); }
                if (segForm.scrollIntoView) {
                    segForm.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                }
            }
        });
    }

    var avisoAdd = document.querySelector('[data-pl-aviso-add]');
    var avisoForm = document.querySelector('[data-pl-aviso-form]');
    if (avisoAdd && avisoForm) {
        avisoAdd.setAttribute('aria-expanded', 'false');
        avisoAdd.addEventListener('click', function () {
            var open = avisoForm.hidden;
            avisoForm.hidden = !open;
            avisoAdd.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) {
                // El foco va al motivo: es el único campo obligatorio y el
                // único por el que se abre esto.
                var ta = avisoForm.querySelector('textarea');
                if (ta) { ta.focus(); }
            }
        });
    }

    /* =====================================================================
     * El buscador: árbol de grupos y «Mis grupos»
     * ---------------------------------------------------------------------
     * Filtra lo que YA está pintado: ni una consulta, ni una recarga. Con
     * veintiocho grupos, encontrar el tuyo era leer la lista entera; con
     * trescientos chavales en la vista A-Z, más todavía.
     *
     * Se busca sobre el texto de la fila entera (código, nombre, curso,
     * monitores; o nombre, grupo y edad en las filas de personas), sin acentos
     * y sin mayúsculas, porque nadie escribe «Emaús» con tilde en un buscador.
     * Las cabeceras se esconden cuando se quedan sin filas: una cabecera «COM»
     * sola es peor que nada.
     * ===================================================================== */

    // Lo filtrable, en un sitio: tarjetas de grupo (árbol y «Mis grupos») y
    // filas de persona (`sticpa_pl_person_link_html`). Las filas de MARCAR no
    // entran: allí no hay buscador, y esconder una fila de una lista que se está
    // guardando es pedir un lío.
    // `.pl-list--nav` son filas de navegación (las de la portada de
    // Coordinación): van encima del buscador y no son lo que se busca.
    // `.pl-rowstatic`: los monitores de un grupo que se enseñan sin enlace (a
    // quien no puede abrir sus fichas). Sin contarlos, el primer filtro dejaba
    // su sección escondida para siempre, también al borrar la búsqueda.
    var PL_FILTRABLE = '.pl-list:not(.pl-list--nav) .pl-group, .pl-mine, .pl-list .pl-rowlink, .pl-list .pl-rowstatic';

    var filterInput = document.querySelector('[data-pl-filter]');
    if (filterInput) {
        var emptyMsg = document.querySelector('[data-pl-filter-empty]');
        // «¿Quién no puede salir en fotos?» (Mis grupos, plan 043, fila 9): con
        // el chip apretado solo quedan las filas con `data-pl-sin-fotos`, y el
        // buscador sigue filtrando dentro de esas.
        var fotosChip = document.querySelector('[data-pl-filtro-fotos]');
        var soloSinFotos = false;
        // Los chips de curso de Grupos y fichas (cursos y A-Z, 16/10/2026):
        // '' = todos, 'sin-grupo' = quien no tiene grupo, o la clave de curso
        // que lleva cada fila en `data-pl-curso`.
        var cursoChips = Array.prototype.slice.call(document.querySelectorAll('[data-pl-curso-chip]'));
        var cursoSel = '';

        // Se guardan las filas y su texto normalizado UNA vez: normalizar en
        // cada pulsación es trabajo repetido sobre algo que no cambia.
        // Sin el texto de las marcas («No se va solo/a», «Alergia…»): si no,
        // buscar «Sol» o «Ale» sacaba a todos los que llevan una.
        var rows = [];
        Array.prototype.forEach.call(
            document.querySelectorAll(PL_FILTRABLE),
            function (el) {
                var copia = el.cloneNode(true);
                // Ni los desplegables de «Vincular» (Grupos y fichas, sin
                // grupo): sus opciones son TODOS los grupos, y buscar «C3»
                // sacaría a todo el que no tiene grupo.
                Array.prototype.forEach.call(copia.querySelectorAll('.pl-marcas, select'), function (m) {
                    m.parentNode.removeChild(m);
                });
                rows.push({ el: el, hay: norm(copia.textContent) });
            }
        );

        function norm(str) {
            str = String(str).toLowerCase();
            // Quita los diacríticos: «Emaús» encuentra «emaus» y al revés.
            if (str.normalize) {
                str = str.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            }
            return str.replace(/\s+/g, ' ').trim();
        }

        function apply() {
            var q = norm(filterInput.value);
            var shown = 0;
            rows.forEach(function (row) {
                var hit = (q === '' || row.hay.indexOf(q) !== -1)
                    && (!soloSinFotos || row.el.hasAttribute('data-pl-sin-fotos'))
                    && (cursoSel === ''
                        || (cursoSel === 'sin-grupo'
                            ? row.el.hasAttribute('data-pl-sin-grupo')
                            : row.el.getAttribute('data-pl-curso') === cursoSel));
                // `hidden` y no display: así el CSS de la fila no compite.
                row.el.hidden = !hit;
                if (hit) { shown++; }
            });

            // Cabeceras y sus listas: fuera si no queda nada dentro. Vale
            // igual para la cabecera de etapa del árbol y para el «Monitores» /
            // «Participantes» de la ficha de un grupo.
            Array.prototype.forEach.call(
                document.querySelectorAll('.pl-list'),
                function (list) {
                    var any = !!list.querySelector('.pl-group:not([hidden]), .pl-rowlink:not([hidden]), .pl-rowstatic:not([hidden])');
                    list.hidden = !any;
                    // El título va justo ANTES de la lista en el HTML.
                    var title = list.previousElementSibling;
                    if (title && (title.classList.contains('pl-etapa-title')
                        || title.classList.contains('pl-sec'))) {
                        title.hidden = !any;
                    }
                    // Y su columna (plan 042, COO-5): en escritorio cada etapa
                    // es una columna de la rejilla, y una vacía dejaría el hueco.
                    var col = list.parentElement;
                    if (col && col.classList.contains('pl-etapa-col')) {
                        col.hidden = !any;
                    }
                }
            );

            if (emptyMsg) { emptyMsg.hidden = (shown > 0); }
        }

        filterInput.addEventListener('input', apply);
        /* Un chip de curso: filtra y vuelve AL PRINCIPIO de la lista (justo
           bajo los chips, que van pegados). Si la lista ya se ve desde
           arriba, no se mueve nada. Tocar el apretado lo suelta. */
        var cursoBar = document.querySelector('[data-pl-gente-chips]');
        cursoChips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                var k = chip.getAttribute('data-pl-curso-chip') || '';
                cursoSel = (k === cursoSel) ? '' : k;
                cursoChips.forEach(function (c) {
                    c.setAttribute('aria-pressed', ((c.getAttribute('data-pl-curso-chip') || '') === cursoSel) ? 'true' : 'false');
                });
                apply();
                var first = null;
                rows.some(function (r) {
                    if (!r.el.hidden) { first = r.el.closest('.pl-list'); }
                    return !!first;
                });
                if (first && cursoBar && first.getBoundingClientRect) {
                    var title = first.previousElementSibling;
                    var anchor = (title && !title.hidden && title.classList.contains('pl-etapa-title')) ? title : first;
                    var now = window.pageYOffset || document.documentElement.scrollTop || 0;
                    var y = anchor.getBoundingClientRect().top + now - cursoBar.getBoundingClientRect().height - 8;
                    if (now > y) {
                        try {
                            window.scrollTo({ top: Math.max(0, y), behavior: REDUCED ? 'auto' : 'smooth' });
                        } catch (e) {
                            window.scrollTo(0, Math.max(0, y));
                        }
                    }
                }
            });
        });
        if (fotosChip) {
            fotosChip.addEventListener('click', function () {
                soloSinFotos = !soloSinFotos;
                fotosChip.setAttribute('aria-pressed', soloSinFotos ? 'true' : 'false');
                apply();
            });
        }
        // Escape limpia y devuelve la lista entera, que es lo que se espera de
        // un campo de búsqueda en cualquier sitio.
        filterInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && filterInput.value !== '') {
                ev.preventDefault();
                filterInput.value = '';
                apply();
            }
        });
    }

    /* =====================================================================
     * «Asignar grupos» (Grupos y fichas, cursos y A-Z, 16/10/2026)
     * ---------------------------------------------------------------------
     * Los desplegables de «Vincular» de cada fila sin grupo salen solo con el
     * interruptor encendido, y el móvil lo recuerda mientras coordinación
     * reparte. Elegir un grupo ya vincula, con una confirmación: el botón
     * sobra. Sin JavaScript nada de esto pasa y todo sigue como antes.
     * ===================================================================== */
    var gente = document.querySelector('[data-pl-gente]');
    var asignar = document.querySelector('[data-pl-asignar]');
    if (gente && asignar) {
        var CLAVE_ASIGNAR = 'sticpa-pl-asignar';
        var wrapAsignar = document.querySelector('[data-pl-asignar-wrap]');
        if (wrapAsignar) { wrapAsignar.hidden = false; }
        gente.classList.add('is-asignable');
        try {
            if (window.localStorage && localStorage.getItem(CLAVE_ASIGNAR) === '1') {
                asignar.checked = true;
            }
        } catch (e) { /* sin almacenamiento: se empieza apagado */ }
        var pintarAsignar = function () {
            gente.classList.toggle('is-asignando', asignar.checked);
        };
        pintarAsignar();
        asignar.addEventListener('change', function () {
            pintarAsignar();
            try {
                if (window.localStorage) {
                    localStorage.setItem(CLAVE_ASIGNAR, asignar.checked ? '1' : '0');
                }
            } catch (e) { /* no pasa nada: solo no se recuerda */ }
            haptic(8);
        });

        Array.prototype.forEach.call(gente.querySelectorAll('.pl-suelto-act'), function (act) {
            var sel = act.querySelector('select');
            var btn = act.querySelector('button[name="pl_assign_rel"]');
            if (!sel || !btn) { return; }
            sel.addEventListener('change', function () {
                if (sel.value === '') { return; }
                var row = act.closest('.pl-rowwrap');
                var nombre = row ? (row.querySelector('.pl-name') || {}).textContent || '' : '';
                var grupo = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
                if (!window.confirm('¿Vincular a ' + nombre.trim() + ' con ' + grupo.trim() + '?')) {
                    sel.value = '';
                    return;
                }
                act.classList.add('is-busy');
                // `click()` y no `form.submit()`: así viaja el name/value del
                // botón, que es la relación que se vincula.
                btn.click();
            });
        });
    }

    /* =====================================================================
     * El globo de salud (Grupos y fichas, 16/10/2026)
     * ---------------------------------------------------------------------
     * Tocar «Alergia o tratamiento» enseña qué, sin abrir la ficha. El texto
     * se pide al tocar (`stic_pl_salud`, no-store) y se guarda SOLO en memoria
     * mientras la pantalla está abierta: nada de salud en el HTML ni en el
     * almacenamiento del móvil. La pastilla vive dentro del enlace de la fila,
     * así que el toque no navega.
     *
     * El mismo globo enseña la TARJETA de un monitor/a (`data-pl-pop="tarjeta"`,
     * `stic_pl_tarjeta`): los datos traen además sus botones (`acciones`) y, en
     * los dos casos, una `nota` con lo que la delegación no deja ver.
     * ===================================================================== */
    var saludTaps = document.querySelectorAll('[data-pl-salud]');
    if (saludTaps.length) {
        var saludMem = {};
        var pop = null;
        var popDe = null;
        var cerrarPop = function () {
            if (pop) { pop.hidden = true; }
            if (popDe) { popDe.setAttribute('aria-expanded', 'false'); }
            popDe = null;
        };
        var pintarPop = function (el, datos) {
            if (!pop) {
                pop = document.createElement('div');
                pop.className = 'pl-salud-pop';
                pop.setAttribute('role', 'dialog');
                pop.hidden = true;
                document.body.appendChild(pop);
                pop.addEventListener('click', function (ev) { ev.stopPropagation(); });
            }
            pop.innerHTML = '';
            var add = function (tag, cls, txt) {
                var n = document.createElement(tag);
                if (cls) { n.className = cls; }
                if (txt !== undefined) { n.textContent = txt; }
                pop.appendChild(n);
                return n;
            };
            var tarjeta = el.getAttribute('data-pl-pop') === 'tarjeta';
            pop.classList.toggle('pl-salud-pop--tarjeta', tarjeta);
            if (datos === null) {
                add('p', 'pl-salud-pop-msg', 'Cargando…');
            } else if (datos.error) {
                add('p', 'pl-salud-pop-msg', datos.error);
            } else if (!datos.items.length && !datos.nota) {
                add('p', 'pl-salud-pop-msg', 'Sin detalle en su ficha.');
            } else {
                datos.items.forEach(function (it) {
                    add('span', 'pl-salud-pop-label', it.label);
                    var valor = add(it.href ? 'a' : 'span', 'pl-salud-pop-text', it.text);
                    if (it.href) { valor.href = it.href; }
                });
                if (datos.acciones.length) {
                    var botones = add('div', 'pl-salud-pop-acts');
                    datos.acciones.forEach(function (a) {
                        var b = document.createElement('a');
                        b.className = 'pl-salud-pop-act';
                        b.href = a.href;
                        b.textContent = a.text;
                        if (a.href.indexOf('https:') === 0) { b.target = '_blank'; b.rel = 'noopener'; }
                        botones.appendChild(b);
                    });
                }
                if (datos.nota) { add('p', 'pl-salud-pop-nota', datos.nota); }
            }
            pop.setAttribute('aria-label', tarjeta ? 'Tarjeta' : 'Salud');
            pop.hidden = false;
            // Debajo de la pastilla, sin salirse de la pantalla.
            var r = el.getBoundingClientRect();
            var sx = window.pageXOffset || 0;
            var sy = window.pageYOffset || 0;
            var ancho = Math.min(320, document.documentElement.clientWidth - 24);
            pop.style.width = ancho + 'px';
            var left = Math.max(12, Math.min(r.left, document.documentElement.clientWidth - ancho - 12));
            pop.style.left = (left + sx) + 'px';
            pop.style.top = (r.bottom + sy + 6) + 'px';
        };
        var abrir = function (el) {
            if (popDe === el) { cerrarPop(); return; }
            cerrarPop();
            popDe = el;
            el.setAttribute('aria-expanded', 'true');
            var url = el.getAttribute('data-pl-salud');
            var tarjeta = el.getAttribute('data-pl-pop') === 'tarjeta';
            if (saludMem[url]) { pintarPop(el, saludMem[url]); return; }
            pintarPop(el, null);
            fetch(url, { credentials: 'same-origin', cache: 'no-store' })
                .then(function (res) { return res.json(); })
                .then(function (json) {
                    var datos = (json && json.success && json.data)
                        ? { items: json.data.items || [], acciones: json.data.acciones || [], nota: json.data.nota || '' }
                        : { error: tarjeta ? 'No se ha podido cargar.' : 'No se ha podido cargar. Mira su ficha.' };
                    if (!datos.error) { saludMem[url] = datos; }
                    if (popDe === el) { pintarPop(el, datos); }
                })
                .catch(function () {
                    if (popDe === el) { pintarPop(el, { error: tarjeta ? 'Necesitas conexión para verlo.' : 'Sin conexión: el detalle está en su ficha.' }); }
                });
            haptic(8);
        };
        Array.prototype.forEach.call(saludTaps, function (el) {
            el.setAttribute('aria-expanded', 'false');
            el.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                abrir(el);
            });
            el.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    ev.stopPropagation();
                    abrir(el);
                }
            });
        });
        document.addEventListener('click', cerrarPop);
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { cerrarPop(); }
        });
        window.addEventListener('resize', cerrarPop);
    }
}());
