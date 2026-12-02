<?php
use SIUToba\rest\rest;
use SIUToba\rest\lib\modelable;
use SIUToba\rest\lib\rest_error;

require_once dirname(__FILE__) . '/../informes/guarani_carga.php';

/**
 * @description Los docentes ya cargados en SIU Guarani, por comision y rol
 *
 * GET /rest/guarani?ano_academico=2027
 *   Los cargados de ese anio: [{ano_academico, cod_guarani, cod_carrera,
 *   plan_guarani, periodo, legajo, rol, docente, cargado, cargado_por}].
 *
 * POST /rest/guarani
 *   {"quien": "Nombre en deptos", "ano_academico": "2027",
 *    "cargar": [{"cod_guarani", "cod_carrera", "plan_guarani", "periodo",
 *                "legajo", "rol", "docente"}, ...],
 *    "quitar": [mismas claves, ...]}
 *   Marca o desmarca en una transaccion. Devuelve {ano_academico, cargadas,
 *   quitadas, sin_cambio}. Solo para el usuario de alta de deptos (como
 *   /rest/inscriptos).
 *
 * Una comision es la materia (cod_guarani) en una carrera y un plan (las
 * versiones van juntas) en un periodo; de cada docente cuentan el legajo y el
 * rol. Lo usa deptos ("Equipos para Guarani": guarani.py, catedras.py). Ver
 * php/informes/guarani_carga.php. Archivo en ASCII.
 */
class recurso_guarani implements modelable
{
	const USUARIO = 'deptos_alta';

	static function _get_modelos()
	{
		return array();
	}

	static function get_list()
	{
		$ano = trim((string) ($_GET['ano_academico'] ?? ''));
		if (!preg_match('/^20[0-9]{2}$/', $ano)) {
			throw new rest_error(400, 'Falta ano_academico (AAAA).');
		}
		rest::response()->get(guarani_carga::filas((int) $ano));
	}

	static function post_list()
	{
		$u = rest::usuario();
		if (!$u || $u->get_usuario() !== self::USUARIO) {
			throw new rest_error(403, 'Este recurso es solo para el usuario de alta de deptos.');
		}
		$cuerpo = rest::request()->get_body_json();
		if (!is_array($cuerpo)) {
			throw new rest_error(400, 'El cuerpo tiene que ser un objeto JSON.');
		}
		$ano = isset($cuerpo['ano_academico']) ? trim((string) $cuerpo['ano_academico']) : '';
		if (!preg_match('/^20[0-9]{2}$/', $ano)) {
			throw new rest_error(400, 'Falta "ano_academico" o no es un anio.');
		}
		$listas = array();
		foreach (array('cargar', 'quitar') as $clave) {
			$v = isset($cuerpo[$clave]) ? $cuerpo[$clave] : array();
			if (!is_array($v)) {
				throw new rest_error(400, "\"$clave\" tiene que ser una lista.");
			}
			if (count($v) > guarani_carga::MAX_FILAS) {
				throw new rest_error(400, "Demasiadas filas en \"$clave\".");
			}
			try {
				$listas[$clave] = guarani_carga::normalizar($v, $clave);
			} catch (InvalidArgumentException $e) {
				throw new rest_error(400, $e->getMessage());
			}
		}
		if (!$listas['cargar'] && !$listas['quitar']) {
			throw new rest_error(400, 'No hay nada para cargar ni para quitar.');
		}
		$quien = isset($cuerpo['quien']) ? substr(preg_replace('/\s+/', ' ', trim((string) $cuerpo['quien'])), 0, 80) : '';
		$usuario = 'deptos' . ($quien !== '' ? ': ' . $quien : '');
		try {
			$r = guarani_carga::aplicar((int) $ano, $listas['cargar'], $listas['quitar'], $usuario);
		} catch (Exception $e) {
			throw new rest_error(500, 'No se pudo guardar y no se cambio nada.');
		}
		rest::response()->get(array('ano_academico' => (int) $ano) + $r);
	}
}
