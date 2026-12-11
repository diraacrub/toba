/*
 * Catedras: una memoria de Toba por pestana.
 *
 * Toba guarda en la sesion el estado de la operacion en curso (que planificacion
 * se esta editando, el token anti-CSRF, etc.) en una "celda" de memoria. Si no se
 * dice otra cosa todas las pestanas usan la misma ("central"): abrir cualquier
 * operacion en otra pestana pisaba la edicion de la primera, y al guardar ahi
 * Toba descartaba el formulario sin avisar (se perdia lo escrito).
 *
 * Toba ya sabe usar otra celda: el parametro tcm de la URL, y una vez que una
 * pagina se genero con tcm=X, todos sus formularios y enlaces siguen con tcm=X.
 * Este script le da a cada pestana su propia celda:
 *
 *  - El id vive en sessionStorage, que es de cada pestana (y sobrevive a F5).
 *  - Si la pagina llego sin celda (entrada desde deptos o un marcador, F5, una
 *    pestana duplicada), la recarga una vez con la celda de la pestana y tm=1
 *    (la operacion empieza de cero, como desde el menu).
 *  - tcm se saca de la barra de direcciones (Toba lo sigue mandando en los
 *    formularios): asi una pestana nueva abierta desde esta (clic del medio en el
 *    menu, duplicar, copiar la URL) nunca cae en la celda de esta.
 *  - Una pestana duplicada copia el sessionStorage: antes de usar un id se
 *    pregunta por BroadcastChannel si otra pestana ya lo tiene.
 *
 * Las celdas viejas las borra el servidor (catedras_contexto_ejecucion::conf__final).
 * Ventanas especiales de Toba (popup, ajax) y servicios que no son la pagina
 * comun (ts=...) no se tocan.
 */
(function () {
	'use strict';

	var CLAVE = 'catedras_tcm';
	var ESPERA_MS = 250;
	var RESERVADAS = { popup: 1, ajax: 1, lateral: 1 };

	var url, store;
	try {
		url = new URL(window.location.href);
		store = window.sessionStorage;
		store.getItem(CLAVE);
	} catch (e) {
		return;	// sin URL o sin sessionStorage: como antes, celda central
	}
	var ts = url.searchParams.get('ts');
	if (ts && ts !== 'generar_html') { return; }
	var tcm = url.searchParams.get('tcm');
	if (tcm && RESERVADAS[tcm]) { return; }
	if (tcm === 'central' || (tcm && !/^[A-Za-z0-9_]{1,40}$/.test(tcm))) { tcm = null; }

	var mio = store.getItem(CLAVE);
	if (mio && !/^p[A-Za-z0-9]{8,40}$/.test(mio)) { mio = null; }

	function al_azar() {
		var s = '';
		if (window.crypto && window.crypto.getRandomValues) {
			var a = new Uint32Array(3);
			window.crypto.getRandomValues(a);
			for (var i = 0; i < a.length; i++) { s += a[i].toString(36); }
		} else {
			s = Math.random().toString(36).slice(2) + Date.now().toString(36);
		}
		return s.replace(/[^a-z0-9]/g, '').slice(0, 16);
	}
	function nueva() { return 'p' + al_azar(); }

	var yo = al_azar();
	var activa = null;	// la celda de esta pestana, que defiende ante las demas
	var esperando = {};
	var canal = null;
	try {
		if (typeof BroadcastChannel === 'function') { canal = new BroadcastChannel('catedras_tcm'); }
	} catch (e) { canal = null; }
	if (canal) {
		canal.onmessage = function (ev) {
			var m = ev.data || {};
			if (m.tipo === 'de_quien' && activa && m.id === activa && m.yo !== yo) {
				canal.postMessage({ tipo: 'mia', id: activa, para: m.yo });
			} else if (m.tipo === 'mia' && m.para === yo && esperando[m.id]) {
				esperando[m.id](true);
			}
		};
	}

	// cb(true) si otra pestana abierta ya usa esa celda
	function preguntar(id, cb) {
		if (!canal) { cb(false); return; }
		var listo = false;
		function fin(ajena) {
			if (listo) { return; }
			listo = true;
			delete esperando[id];
			cb(ajena);
		}
		esperando[id] = fin;
		canal.postMessage({ tipo: 'de_quien', id: id, yo: yo });
		setTimeout(function () { fin(false); }, ESPERA_MS);
	}

	function usar(id) {
		activa = id;
		store.setItem(CLAVE, id);
		document.documentElement.setAttribute('data-catedras-tcm', id);
		if (url.searchParams.has('tcm') && window.history && history.replaceState) {
			var u = new URL(url.href);
			u.searchParams.delete('tcm');
			try { history.replaceState(history.state, '', u.href); } catch (e) {}
		}
	}

	// La operacion que Toba genero en esta pagina (ai del prefijo de sus vinculos).
	// Hace falta cuando la URL no la dice: la vuelta del login de Keycloak
	// (?huayca=vuelta&code=...) muestra la operacion pedida sin ai en la URL.
	function item_de_la_pagina() {
		try {
			var p = new URL(window.toba_prefijo_vinculo, window.location.href);
			return p.searchParams.get('ai');
		} catch (e) {
			return null;
		}
	}

	function ir_a(id) {
		store.setItem(CLAVE, id);
		var u = new URL(url.href);
		['ah', 'huayca', 'code', 'state', 'session_state', 'iss', 'error', 'error_description'].forEach(function (k) {
			u.searchParams.delete(k);
		});
		if (!u.searchParams.get('ai')) {
			var ai = item_de_la_pagina();
			if (ai) { u.searchParams.set('ai', ai); }
		}
		u.searchParams.set('tcm', id);
		u.searchParams.set('tm', '1');
		u.hash = '';
		window.location.replace(u.href);
	}

	// ir_a lee variables que Toba define en el cuerpo de la pagina
	function cuando_cargue(f) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', f);
		} else {
			f();
		}
	}

	if (tcm && tcm === mio) {
		usar(tcm);	// lo normal: la pestana sigue en su celda
	} else if (tcm) {
		// Llego con una celda que no es la guardada: si nadie la usa, es de esta pestana
		preguntar(tcm, function (ajena) {
			if (ajena) {
				cuando_cargue(function () { ir_a(nueva()); });
			} else {
				usar(tcm);
			}
		});
	} else if (mio) {
		// Sin celda en la URL: F5, entrada desde afuera o pestana duplicada
		preguntar(mio, function (ajena) {
			cuando_cargue(function () { ir_a(ajena ? nueva() : mio); });
		});
	} else {
		cuando_cargue(function () { ir_a(nueva()); });
	}
})();
