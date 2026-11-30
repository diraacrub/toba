<?php
use SIUToba\rest\rest;
use SIUToba\rest\lib\modelable;
use SIUToba\rest\lib\rest_error;

require_once __DIR__ . '/../modelos/modelo_programa.php';

/**
 * @description El contenido de un informe de catedra, para leerlo e imprimirlo
 *
 * GET /rest/informe/{id_informe}
 *
 * Lo usa Gestion Academica (deptos-crub, informe_catedra.py) para mostrarle el
 * informe al docente, al departamento y a Secretaria. Quien puede ver cual lo
 * decide deptos; aca solo se lee. Solo lectura.
 *
 * Devuelve, en UTF-8: los datos de la materia y del dictado (como el
 * formulario de ver informe), el responsable del informe (vista
 * informes_programas: el propio del informe o, si no tiene, el del programa),
 * el equipo del programa como texto (una persona por linea, como en
 * /rest/documentos), los puntos 1 a 10 y 12, el punto 11 (analisis_por_cargo)
 * como lista de filas [{docente, cargo, dedicacion, respeta_plazos, ...,
 * otro}] (null si no es JSON), las firmas y el estado. Sin los comentarios
 * del circuito de aval.
 *
 * 404 si no existe o si su programa esta oculto ("[ocultar]" en
 * observaciones, como en dt_programas). Archivo en ASCII.
 */
class recurso_informe implements modelable
{
	const TEXTOS = array(
		'causas_abandono_desap', 'caract_grupo', 'estrategias', 'consideraciones_interior',
		'analisis_actividades', 'suficiencia_adecuacion', 'evaluacion_ays', 'articulacion',
		'capacitacion', 'otro_analisis',
		'firma_doc_inf', 'firma_dto_inf', 'firma_sac_inf', 'estado_informe',
		'ano_academico', 'periodo_dictado', 'apellido_resp', 'nombre_resp', 'cargo_resp',
		'nombre_materia', 'nombre_carrera', 'plan_ordenanzas', 'cod_guarani', 'cod_carrera',
		'depto', 'depto_principal', 'area', 'orientacion',
	);
	const NUMEROS = array('id_informe', 'id_programa', 'id_materia', 'legajo_resp', 'dni_resp',
		'inscriptos', 'comenzaron', 'aprobaron', 'abandonaron', 'desaprobaron');

	static function _get_modelos()
	{
		return array();
	}

	// La base es LATIN1, pero hay textos guardados con los bytes de UTF-8. Se
	// toma como UTF-8 solo si lo es y no da caracteres raros: hay LATIN1 que
	// por casualidad es UTF-8 valido ("FISIOLOG" . "\xCD\x8D" . "A": una I con
	// tilde y un control pegado, que como UTF-8 seria U+034D, un diacritico
	// combinante; el griego de un texto en UTF-8 si se deja). Sin los
	// caracteres de control (C0 salvo tab y saltos, y C1).
	static function utf8($v)
	{
		if ($v === null) {
			return null;
		}
		$v = trim((string) $v);
		$raro = '/[\x{0080}-\x{009F}\x{0300}-\x{036F}]/u';
		if (! mb_check_encoding($v, 'UTF-8') || preg_match($raro, $v)) {
			$v = mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1');
		}
		return preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u', '', $v);
	}

	static function get($id)
	{
		if (! preg_match('/^[0-9]{1,9}$/', (string) $id)) {
			throw new rest_error(400, 'El id del informe tiene que ser numerico.');
		}
		$sql = 'SELECT i.id_informe, i.inscriptos, i.comenzaron, i.aprobaron, i.abandonaron, i.desaprobaron,
				i.causas_abandono_desap, i.caract_grupo, i.estrategias, i.consideraciones_interior,
				i.analisis_actividades, i.suficiencia_adecuacion, i.evaluacion_ays, i.articulacion,
				i.capacitacion, i.analisis_por_cargo, i.otro_analisis,
				i.firma_doc_inf, i.firma_dto_inf, i.firma_sac_inf, i.estado_informe, i.publicado,
				p.id_programa, p.id_materia_prog AS id_materia, trim(p.ano_academico) AS ano_academico,
				p.periodo_dictado, p.legajo_resp, p.dni_resp, p.apellido_resp, p.nombre_resp, p.cargo_resp,
				p.equipo_catedra,
				m.nombre_materia, m.nombre_carrera, m.plan_ordenanzas, m.cod_guarani, m.cod_carrera,
				m.depto, m.depto_principal, m.area, m.orientacion
			FROM informes i
			JOIN informes_programas p ON p.id_informe_programa = i.id_informe
			JOIN materias m ON m.id_materia = p.id_materia_prog
			WHERE i.id_informe = ' . quote((int) $id) . "
			AND (p.observaciones IS NULL OR p.observaciones NOT ILIKE '%[ocultar]%')";
		$filas = toba::db()->consultar($sql);
		if (! $filas) {
			throw new rest_error(404, 'No hay un informe con ese id.');
		}
		$f = $filas[0];

		$salida = array();
		foreach (self::NUMEROS as $c) {
			$salida[$c] = ($f[$c] === null || $f[$c] === '') ? null : (int) $f[$c];
		}
		foreach (self::TEXTOS as $c) {
			$salida[$c] = self::utf8($f[$c]);
		}
		$salida['estado'] = $salida['estado_informe'];
		unset($salida['estado_informe']);
		$salida['publicado'] = in_array($f['publicado'], array(true, 't', '1', 1), true);

		// El equipo del programa como texto, como en /rest/documentos (normalizar trabaja en LATIN1).
		$eq = modelo_programa::normalizar_programa(array('equipo_catedra' => $f['equipo_catedra']));
		$salida['equipo_catedra'] = self::utf8($eq['equipo_catedra']);

		// Punto 11: el JSON es ASCII (\uXXXX), json_decode lo da en UTF-8. Sin las columnas ocultas.
		$salida['analisis_por_cargo'] = array();
		$crudo = trim((string) $f['analisis_por_cargo']);
		if ($crudo !== '') {
			$lista = json_decode($crudo, true);
			if (! is_array($lista)) {
				$salida['analisis_por_cargo'] = null;
			} else {
				$columnas = array('docente', 'cargo', 'dedicacion', 'respeta_plazos', 'respeta_jerarquia',
					'asistencia', 'puntualidad', 'comunicacion_estudiantes', 'comunicacion_depto',
					'trabajo', 'institucionales', 'otro');
				foreach ($lista as $fila) {
					if (! is_array($fila)) {
						continue;
					}
					$limpia = array();
					foreach ($columnas as $c) {
						$limpia[$c] = isset($fila[$c]) && ! is_array($fila[$c]) ? (string) $fila[$c] : null;
					}
					$salida['analisis_por_cargo'][] = $limpia;
				}
			}
		}
		rest::response()->get($salida);
	}
}
