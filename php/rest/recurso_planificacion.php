<?php
use SIUToba\rest\rest;
use SIUToba\rest\lib\modelable;
use SIUToba\rest\lib\rest_error;

require_once __DIR__ . '/recurso_informe.php';

/**
 * @description El contenido de una planificacion de catedra, para leerla e imprimirla
 *
 * GET /rest/planificacion/{id_planificacion}
 *
 * Lo usa Gestion Academica (deptos-crub, planificacion_catedra.py) para
 * mostrarle la planificacion al docente, al departamento y a Secretaria, como
 * el informe (/rest/informe). Quien puede ver cual lo decide deptos; aca solo
 * se lee. Solo lectura.
 *
 * Es la planificacion de antes de 2027, la del formulario aparte (desde 2027
 * va con el programa, en el formulario integrado). Devuelve, en UTF-8: los
 * datos de la materia y del dictado (como el formulario de ver planificacion),
 * el responsable del programa, los campos de la planificacion tal como los
 * guarda el editor (HTML: quien los muestra los tiene que limpiar), las firmas,
 * el estado y si el docente la ve (publicado, el de su programa). Sin los
 * comentarios ni las opiniones del circuito de aval.
 *
 * 404 si no existe o si su programa esta oculto ("[ocultar]" en
 * observaciones, como en dt_programas). Archivo en ASCII.
 */
class recurso_planificacion implements modelable
{
	// Los del formulario, en su orden (el HTML del editor).
	const CONTENIDO = array(
		'equipo_catedra_planif', 'dist_horaria_planif', 'horarios_consulta',
		'actividades_internas', 'actividades_externas', 'libros_pub', 'apuntes_pub',
		'guia_trabajos_pub', 'otras_tareas', 'bibliografia_pedida', 'publicaciones_periodicas',
	);
	const TEXTOS = array(
		'firma_doc_planif', 'firma_dto_planif', 'firma_sac_planif', 'estado_planificacion',
		'ano_academico', 'periodo_dictado', 'apellido_resp', 'nombre_resp', 'cargo_resp',
		'nombre_materia', 'nombre_carrera', 'plan_ordenanzas', 'cod_guarani', 'cod_carrera',
		'depto', 'depto_principal', 'area', 'orientacion',
	);
	const NUMEROS = array('id_planificacion', 'id_programa', 'id_materia', 'legajo_resp', 'dni_resp');

	static function _get_modelos()
	{
		return array();
	}

	static function get($id)
	{
		if (! preg_match('/^[0-9]{1,9}$/', (string) $id)) {
			throw new rest_error(400, 'El id de la planificacion tiene que ser numerico.');
		}
		$sql = 'SELECT pl.id_planificacion, ' . implode(', ', array_map(function ($c) {
				return "pl.$c";
			}, self::CONTENIDO)) . ',
				pl.firma_doc_planif, pl.firma_dto_planif, pl.firma_sac_planif, pl.estado_planificacion,
				p.id_programa, p.id_materia_prog AS id_materia, trim(p.ano_academico) AS ano_academico,
				p.periodo_dictado, p.legajo_resp, p.dni_resp, p.apellido_resp, p.nombre_resp, p.cargo_resp,
				p.publicado,
				m.nombre_materia, m.nombre_carrera, m.plan_ordenanzas, m.cod_guarani, m.cod_carrera,
				m.depto, m.depto_principal, m.area, m.orientacion
			FROM planificaciones pl
			JOIN programas p ON p.id_programa = pl.id_prog_planif
			JOIN materias m ON m.id_materia = p.id_materia_prog
			WHERE pl.id_planificacion = ' . quote((int) $id) . "
			AND (p.observaciones IS NULL OR p.observaciones NOT ILIKE '%[ocultar]%')";
		$filas = toba::db()->consultar($sql);
		if (! $filas) {
			throw new rest_error(404, 'No hay una planificacion con ese id.');
		}
		$f = $filas[0];

		$salida = array();
		foreach (self::NUMEROS as $c) {
			$salida[$c] = ($f[$c] === null || $f[$c] === '') ? null : (int) $f[$c];
		}
		foreach (array_merge(self::TEXTOS, self::CONTENIDO) as $c) {
			$salida[$c] = recurso_informe::utf8($f[$c]);
		}
		$salida['estado'] = $salida['estado_planificacion'];
		unset($salida['estado_planificacion']);
		$salida['publicado'] = in_array($f['publicado'], array(true, 't', '1', 1), true);
		rest::response()->get($salida);
	}
}
