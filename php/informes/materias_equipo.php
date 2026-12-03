<?php
/**
 * El equipo de cada materia por anio (huayca.materias_equipo, ver
 * deploy/sql/materias_equipo.sql), tal como lo trae el informe de Mocovi.
 *
 * Lo escribe POST /rest/mocovi-anio (catedras_mocovi, primer paso) cada vez
 * que Secretaria aplica el informe en deptos (siempre completo, siempre
 * simulado antes). Por anio:
 *   - fila identica (las columnas de Mocovi y el anio) y activa: no se toca;
 *   - fila de la tabla que no viene en el informe: pasa a 'borrado';
 *   - fila borrada que vuelve identica: se reactiva (conserva observaciones);
 *   - fila nueva: se agrega.
 *
 * Lo lee el informe de catedra: opciones() da los docentes de un dictado para
 * el select del punto 11, activos y dados de baja en el anio; vigentes() da el
 * equipo vigente (los activos), que muestra el encabezado del informe en
 * borrador y /rest/documentos (Mis catedras, en deptos).
 *
 * Los textos van en LATIN1, como la base (la API REST ya convierte el JSON).
 * Archivo en ASCII.
 */
class materias_equipo
{
	const TABLA = 'huayca.materias_equipo';
	/** Desde que anio el equipo vigente sale de esta tabla (como catedras_actualizar::DESDE). */
	const DESDE = 2027;

	/** Columna de la tabla => clave de la fila que manda deptos (la de programa_mocovi). */
	static $COLUMNAS = array(
		'materia' => 'materia',
		'cod_guarani' => 'cod_siu',
		'cod_carrera' => 'carrera',
		'plan_mocovi' => 'ordenanza',
		'docente' => 'docente',
		'legajo' => 'legajo',
		'categoria' => 'categoria',
		'id_designacion' => 'desig',
		'modulo' => 'modulo',
		'rol' => 'rol',
		'periodo' => 'periodo',
	);

	static function db()
	{
		return toba::db('catedras');
	}

	/** Espacios de mas afuera y adentro, como los deja deptos. */
	static function limpio($v)
	{
		return trim(preg_replace('/\s+/', ' ', (string) $v));
	}

	/** La clave de "fila identica": las columnas de Mocovi, en orden. */
	static function clave($fila)
	{
		$partes = array();
		foreach (array_keys(self::$COLUMNAS) as $c) {
			$partes[] = self::limpio(isset($fila[$c]) ? $fila[$c] : '');
		}
		return implode("\x1f", $partes);
	}

	/**
	 * Las filas que manda deptos (claves de $COLUMNAS) -> filas con las
	 * columnas de la tabla. Levanta Exception con el numero de fila si falta algo.
	 */
	static function normalizar($filas)
	{
		$salida = array();
		foreach (array_values($filas) as $i => $f) {
			$r = array();
			foreach (self::$COLUMNAS as $columna => $campo) {
				$v = (is_array($f) && isset($f[$campo]) && !is_array($f[$campo])) ? self::limpio($f[$campo]) : '';
				$r[$columna] = $v;
			}
			foreach (array('cod_guarani', 'cod_carrera', 'plan_mocovi', 'docente', 'legajo') as $obligatoria) {
				if ($r[$obligatoria] === '') {
					throw new InvalidArgumentException('La fila ' . ($i + 2) . " del informe no tiene $obligatoria.");
				}
			}
			$salida[] = $r;
		}
		return $salida;
	}

	/**
	 * {cod_guarani|cod_carrera|plan_mocovi => id_materia} del catalogo. Si dos
	 * materias tienen la misma clave (pasa con Ingles: las de 2025, 6, 42,
	 * 207..., y las que se crearon para 2026, 737 a 745), va la que tiene
	 * programa ese anio; si no, la que tuvo el anio anterior; si no, la de id
	 * mas bajo. deptos usa la misma regla (programas._indice_catalogo).
	 */
	static function indice_materias($ano = null)
	{
		$indice = array();
		$filas = self::db()->consultar('SELECT id_materia, trim(cod_guarani) AS c, trim(cod_carrera) AS k,
			trim(plan_mocovi) AS p FROM huayca.materias m ' . self::orden_preferida($ano, 'm'));
		foreach ($filas as $m) {
			$k = $m['c'] . '|' . $m['k'] . '|' . $m['p'];
			if (!isset($indice[$k])) {
				$indice[$k] = (int) $m['id_materia'];
			}
		}
		return $indice;
	}

	/**
	 * El ORDER BY de las materias del catalogo ('m' es su alias) para quedarse
	 * con la primera de cada clave repetida: la que tiene programa ese anio,
	 * despues la del anio anterior, despues la de id mas bajo. Sin anio, solo
	 * por id.
	 */
	static function orden_preferida($ano, $m)
	{
		if ($ano === null || !(int) $ano) {
			return 'ORDER BY ' . $m . '.id_materia';
		}
		$con = function ($a) use ($m) {
			return '(EXISTS (SELECT 1 FROM huayca.programas p WHERE p.id_materia_prog = ' . $m
				. ".id_materia AND trim(p.ano_academico) = '" . (int) $a . "')) DESC";
		};
		return 'ORDER BY ' . $con($ano) . ', ' . $con((int) $ano - 1) . ', ' . $m . '.id_materia';
	}

	/** Lo que hay en la tabla para ese anio: {clave => fila}. */
	static function existentes($ano)
	{
		$salida = array();
		$filas = self::db()->consultar('SELECT * FROM ' . self::TABLA . ' WHERE ano_academico = ' . (int) $ano
			. ' ORDER BY id_materia_equipo');
		foreach ($filas as $f) {
			$k = self::clave($f);
			// Si hubiera dos identicas (no deberia), cuenta la activa.
			if (!isset($salida[$k]) || $f['estado'] === 'activo') {
				$salida[$k] = $f;
			}
		}
		return $salida;
	}

	/**
	 * La clave de un dictado para el alcance: materia (codigo SIU, carrera,
	 * plan de Mocovi) y periodo, de una fila de la tabla o del alcance.
	 */
	static function clave_alcance($fila)
	{
		$partes = array();
		foreach (array('cod_guarani', 'cod_carrera', 'plan_mocovi', 'periodo') as $c) {
			$partes[] = self::limpio(isset($fila[$c]) && !is_array($fila[$c]) ? $fila[$c] : '');
		}
		return implode('|', $partes);
	}

	/**
	 * Que pasaria al aplicar el informe de ese anio. Devuelve
	 * array('agregar' => filas, 'reactivar' => filas de la tabla,
	 *       'borrar' => filas de la tabla, 'iguales' => n, 'repetidas' => n,
	 *       'sin_materia' => filas nuevas que no estan en el catalogo).
	 *
	 * $alcance: null es el informe completo (lo que no viene se borra). Si no,
	 * {clave_alcance => true} de los dictados que se aplican: las filas que
	 * vienen tienen que ser de esos dictados y solo se borra lo de esos
	 * dictados; el resto de la tabla no se toca.
	 */
	static function planificar($ano, $filas, $alcance = null)
	{
		$ano = (int) $ano;
		$existentes = self::existentes($ano);
		if ($alcance !== null) {
			foreach ($filas as $i => $f) {
				if (!isset($alcance[self::clave_alcance($f)])) {
					throw new InvalidArgumentException('La fila ' . ($i + 2) . ' del equipo no es de los dictados que se aplican.');
				}
			}
			foreach ($existentes as $k => $e) {
				if (!isset($alcance[self::clave_alcance($e)])) {
					unset($existentes[$k]);
				}
			}
		}
		$indice = self::indice_materias($ano);
		$plan = array('agregar' => array(), 'reactivar' => array(), 'borrar' => array(),
			'iguales' => 0, 'repetidas' => 0, 'sin_materia' => array());
		$vistas = array();
		foreach ($filas as $f) {
			$k = self::clave($f);
			if (isset($vistas[$k])) {
				$plan['repetidas']++;
				continue;
			}
			$vistas[$k] = true;
			if (isset($existentes[$k])) {
				if ($existentes[$k]['estado'] === 'activo') {
					$plan['iguales']++;
				} else {
					$plan['reactivar'][] = $existentes[$k];
				}
				continue;
			}
			$km = $f['cod_guarani'] . '|' . $f['cod_carrera'] . '|' . $f['plan_mocovi'];
			$f['id_materia'] = isset($indice[$km]) ? $indice[$km] : null;
			if ($f['id_materia'] === null) {
				$plan['sin_materia'][] = $f;
			}
			$plan['agregar'][] = $f;
		}
		foreach ($existentes as $k => $e) {
			if (!isset($vistas[$k]) && $e['estado'] === 'activo') {
				$plan['borrar'][] = $e;
			}
		}
		return $plan;
	}

	/**
	 * Aplica el informe dentro de una transaccion que ya abrio quien llama
	 * (catedras_mocovi::aplicar): vuelve a planificar (lo que se simulo puede
	 * haber cambiado) y escribe. Devuelve el plan aplicado.
	 */
	static function aplicar_en($db, $ano, $filas, $usuario, $alcance = null)
	{
		$ano = (int) $ano;
		$usuario = substr((string) $usuario, 0, 100);
		$plan = self::planificar($ano, $filas, $alcance);
		$q = function ($v) use ($db) {
			return $v === null ? 'NULL' : $db->quote($v);
		};
		$columnas = array_keys(self::$COLUMNAS);
		foreach ($plan['agregar'] as $f) {
			$valores = array((string) $ano);
			foreach ($columnas as $c) {
				$valores[] = $q($f[$c]);
			}
			$valores[] = $f['id_materia'] === null ? 'NULL' : (string) (int) $f['id_materia'];
			$valores[] = $q($usuario);
			$db->ejecutar('INSERT INTO ' . self::TABLA . ' (ano_academico, ' . implode(', ', $columnas)
				. ', id_materia, actualizado_por) VALUES (' . implode(', ', $valores) . ')');
		}
		$ids = function ($lista) {
			return implode(', ', array_map(function ($f) {
				return (string) (int) $f['id_materia_equipo'];
			}, $lista));
		};
		if (!empty($plan['reactivar'])) {
			$db->ejecutar('UPDATE ' . self::TABLA . " SET estado = 'activo', baja = NULL, actualizado = now(),
				actualizado_por = " . $q($usuario) . ' WHERE id_materia_equipo IN (' . $ids($plan['reactivar']) . ')');
		}
		if (!empty($plan['borrar'])) {
			$db->ejecutar('UPDATE ' . self::TABLA . " SET estado = 'borrado', baja = now(), actualizado = now(),
				actualizado_por = " . $q($usuario) . ' WHERE id_materia_equipo IN (' . $ids($plan['borrar']) . ')');
		}
		if ($plan['agregar'] || $plan['reactivar'] || $plan['borrar']) {
			$obs = 'Informe de Mocovi ' . $ano . ($alcance !== null ? ' (' . count($alcance) . ' dictados)' : '') . ': ' . count($plan['agregar']) . ' agregadas, '
				. count($plan['reactivar']) . ' reactivadas, ' . count($plan['borrar']) . ' borradas, '
				. $plan['iguales'] . ' sin cambios';
			$db->ejecutar('INSERT INTO huayca.movimientos (nombre_tabla, id_tabla, fecha_movimiento, tipo_movimiento,
				usuario_movimiento, observaciones, estado_mov) VALUES (' . $q('materias_equipo') . ', ' . $ano
				. ', now(), ' . $q('Informe de Mocovi') . ', ' . $q($usuario) . ', ' . $q($obs) . ', NULL)');
		}
		return $plan;
	}

	//-------------------------------------------------------------------------
	// El equipo vigente: los activos de cada dictado
	//-------------------------------------------------------------------------

	/**
	 * Las filas de ese anio por materia: {cod_guarani|cod_carrera|plan_mocovi =>
	 * filas (activas y borradas)}. Una sola consulta para todos los programas.
	 */
	static function del_anio($ano)
	{
		$salida = array();
		$filas = self::db()->consultar('SELECT cod_guarani, cod_carrera, plan_mocovi, docente, legajo, categoria,
				rol, periodo, estado FROM ' . self::TABLA . ' WHERE ano_academico = ' . (int) $ano
			. ' ORDER BY id_materia_equipo');
		foreach ($filas as $f) {
			$salida[self::clave_materia($f['cod_guarani'], $f['cod_carrera'], $f['plan_mocovi'])][] = $f;
		}
		return $salida;
	}

	static function clave_materia($cod_guarani, $cod_carrera, $plan_mocovi)
	{
		return self::limpio($cod_guarani) . '|' . self::limpio($cod_carrera) . '|' . self::limpio($plan_mocovi);
	}

	/**
	 * Las filas del periodo del dictado; si en ese periodo no hay nadie (ni
	 * activo ni de baja), las de cualquier periodo del anio. Como opciones().
	 */
	static function del_periodo($filas, $periodo)
	{
		$periodo = strtoupper(self::limpio($periodo));
		$del_periodo = array_filter($filas, function ($f) use ($periodo) {
			return strtoupper(self::limpio($f['periodo'])) === $periodo;
		});
		return empty($del_periodo) ? $filas : $del_periodo;
	}

	/**
	 * El equipo vigente de un dictado, de las filas de la materia (del_anio):
	 * los activos del periodo, los responsables primero, una vez cada legajo y
	 * categoria. Como guarda el equipo programas.equipo_catedra: lista de
	 * array(apellido, nombre, legajo, cargo, dedicacion). Vacio si no hay nadie.
	 */
	static function vigentes($filas, $periodo)
	{
		$activos = array_filter(self::del_periodo($filas, $periodo), function ($f) {
			return $f['estado'] === 'activo';
		});
		usort($activos, function ($a, $b) {
			$ra = stripos((string) $a['rol'], 'RES') === 0 ? 0 : 1;
			$rb = stripos((string) $b['rol'], 'RES') === 0 ? 0 : 1;
			return $ra !== $rb ? $ra - $rb : strcmp(self::limpio($a['docente']), self::limpio($b['docente']));
		});
		$salida = array();
		$vistos = array();
		foreach ($activos as $f) {
			$k = self::clave_opcion($f['legajo'], $f['categoria']);
			if (isset($vistos[$k])) {
				continue;
			}
			$vistos[$k] = true;
			$partes = explode(',', self::limpio($f['docente']), 2);
			list($cargo, $ded) = self::cargo_dedicacion($f['categoria']);
			$salida[] = array(trim($partes[0]), isset($partes[1]) ? trim($partes[1]) : '',
				self::limpio($f['legajo']), $cargo, $ded);
		}
		return $salida;
	}

	/**
	 * Las personas vigentes de un dictado con su rol, para la carga en SIU
	 * Guarani (GET /rest/documentos, roles_vigentes): los activos del periodo
	 * (con la misma regla que vigentes), una vez cada legajo y rol. La
	 * categoria no cuenta: quien tiene dos designaciones con el mismo rol va
	 * una sola vez; quien es Resp y Aux, dos. Lista de array(apellido, nombre,
	 * legajo, rol), los responsables primero.
	 */
	static function roles_vigentes($filas, $periodo)
	{
		$activos = array_filter(self::del_periodo($filas, $periodo), function ($f) {
			return $f['estado'] === 'activo';
		});
		usort($activos, function ($a, $b) {
			$ra = stripos((string) $a['rol'], 'RES') === 0 ? 0 : 1;
			$rb = stripos((string) $b['rol'], 'RES') === 0 ? 0 : 1;
			return $ra !== $rb ? $ra - $rb : strcmp(self::limpio($a['docente']), self::limpio($b['docente']));
		});
		$salida = array();
		$vistos = array();
		foreach ($activos as $f) {
			$legajo = ltrim(self::limpio($f['legajo']), '0');
			$rol = self::limpio($f['rol']);
			$k = $legajo . '|' . strtoupper($rol);
			if ($legajo === '' || isset($vistos[$k])) {
				continue;
			}
			$vistos[$k] = true;
			$partes = explode(',', self::limpio($f['docente']), 2);
			$salida[] = array(trim($partes[0]), isset($partes[1]) ? trim($partes[1]) : '', $legajo, $rol);
		}
		return $salida;
	}

	/** El equipo vigente de un dictado (una consulta: para un solo programa). */
	static function vigentes_de($cod_guarani, $cod_carrera, $plan_mocovi, $ano, $periodo)
	{
		$db = self::db();
		$filas = $db->consultar('SELECT docente, legajo, categoria, rol, periodo, estado FROM ' . self::TABLA
			. ' WHERE ano_academico = ' . (int) $ano
			. ' AND cod_guarani = ' . $db->quote(self::limpio($cod_guarani))
			. ' AND cod_carrera = ' . $db->quote(self::limpio($cod_carrera))
			. ' AND plan_mocovi = ' . $db->quote(self::limpio($plan_mocovi))
			. ' ORDER BY id_materia_equipo');
		return self::vigentes($filas, $periodo);
	}

	/**
	 * La foto del equipo de un informe al enviarlo (informes.equipo_inf): el
	 * vigente de su dictado, desde catedras_actualizar::DESDE. JSON en ASCII
	 * (\uXXXX), como programas.equipo_catedra. Sin filas en la tabla (materias
	 * que no estan en Mocovi), no guarda nada: queda el equipo del programa.
	 */
	static function guardar_foto_informe($id_informe)
	{
		$db = self::db();
		$i = $db->consultar_fila('SELECT m.cod_guarani, m.cod_carrera, m.plan_mocovi, trim(p.ano_academico) AS ano,
				p.periodo_dictado FROM huayca.informes i JOIN huayca.programas p ON p.id_programa = i.id_prog_informe
				JOIN huayca.materias m ON m.id_materia = p.id_materia_prog WHERE i.id_informe = ' . (int) $id_informe);
		if (!$i || (int) $i['ano'] < self::DESDE) {
			return;
		}
		$equipo = self::vigentes_de($i['cod_guarani'], $i['cod_carrera'], $i['plan_mocovi'], $i['ano'], $i['periodo_dictado']);
		if (!$equipo) {
			return;
		}
		$json = json_encode(self::a_utf8($equipo));
		if ($json !== false) {
			$db->ejecutar('UPDATE huayca.informes SET equipo_inf = ' . $db->quote($json) . ' WHERE id_informe = ' . (int) $id_informe);
		}
	}

	/** De LATIN1 (la base) a UTF-8, para json_encode. */
	static function a_utf8($v)
	{
		if (is_array($v)) {
			return array_map(array('materias_equipo', 'a_utf8'), $v);
		}
		return mb_convert_encoding((string) $v, 'UTF-8', 'ISO-8859-1');
	}

	//-------------------------------------------------------------------------
	// El select del informe (punto 11)
	//-------------------------------------------------------------------------

	/** 'JTP3' -> array('JTP', '3'). ASD es JTP, como en el equipo de los programas. */
	static function cargo_dedicacion($categoria)
	{
		$c = strtoupper(str_replace(array(' ', '-'), '', (string) $categoria));
		$cargo = substr($c, 0, 3);
		$ded = substr($c, 3, 1);
		if ($cargo === 'ASD') {
			$cargo = 'JTP';
		}
		return array($cargo, $ded === false ? '' : $ded);
	}

	/** Las palabras de un nombre, sin tildes ni mayusculas ni comas, ordenadas. */
	static function palabras($nombre)
	{
		$t = strtr(strtoupper((string) $nombre), "\xe1\xe9\xed\xf3\xfa\xfc\xf1\xc1\xc9\xcd\xd3\xda\xdc\xd1",
			'AEIOUUNAEIOUUN');
		$p = preg_split('/[^A-Z]+/', $t, -1, PREG_SPLIT_NO_EMPTY);
		sort($p);
		return implode(' ', $p);
	}

	/**
	 * La opcion de $opciones (las de opciones()) cuyo docente tiene las mismas
	 * palabras que $nombre, si es una sola persona (un legajo; si tiene dos
	 * categorias, no se elige). null si no hay o hay dudas.
	 */
	static function por_nombre($nombre, $opciones)
	{
		$buscado = self::palabras($nombre);
		if ($buscado === '') {
			return null;
		}
		$encontradas = array();
		foreach ($opciones as $k => $o) {
			if (!empty($o['legajo']) && self::palabras($o['docente']) === $buscado) {
				$encontradas[$k] = $o['legajo'];
			}
		}
		return count($encontradas) === 1 ? key($encontradas) : null;
	}

	/** La clave de una opcion del select: legajo y categoria ('57390|JTP3'). */
	static function clave_opcion($legajo, $categoria)
	{
		return self::limpio($legajo) . '|' . strtoupper(self::limpio($categoria));
	}

	/**
	 * Los docentes de un dictado para el select: los de la materia (cod_guarani,
	 * cod_carrera, plan_mocovi) en ese anio y periodo; si en ese periodo no hay
	 * nadie, los de cualquier periodo del anio. Una opcion por legajo y
	 * categoria, activos primero. Vacio si la materia no esta en la tabla
	 * (entonces el informe usa texto libre).
	 *
	 * Devuelve array(clave => array('clave', 'descripcion', 'docente', 'legajo',
	 * 'categoria', 'cargo', 'dedicacion', 'activo')).
	 */
	static function opciones($cod_guarani, $cod_carrera, $plan_mocovi, $ano, $periodo = null)
	{
		$db = self::db();
		$sql = 'SELECT docente, legajo, categoria, periodo, estado FROM ' . self::TABLA
			. ' WHERE ano_academico = ' . (int) $ano
			. ' AND cod_guarani = ' . $db->quote(self::limpio($cod_guarani))
			. ' AND cod_carrera = ' . $db->quote(self::limpio($cod_carrera))
			. ' AND plan_mocovi = ' . $db->quote(self::limpio($plan_mocovi))
			. ' ORDER BY docente, categoria';
		$filas = $db->consultar($sql);
		$periodo = strtoupper(self::limpio($periodo));
		$del_periodo = array_filter($filas, function ($f) use ($periodo) {
			return strtoupper(self::limpio($f['periodo'])) === $periodo;
		});
		if (!empty($del_periodo)) {
			$filas = $del_periodo;
		}
		$opciones = array();
		foreach ($filas as $f) {
			$k = self::clave_opcion($f['legajo'], $f['categoria']);
			$activo = $f['estado'] === 'activo';
			if (isset($opciones[$k])) {
				$opciones[$k]['activo'] = $opciones[$k]['activo'] || $activo;
				continue;
			}
			list($cargo, $ded) = self::cargo_dedicacion($f['categoria']);
			$opciones[$k] = array('clave' => $k, 'docente' => self::limpio($f['docente']),
				'legajo' => self::limpio($f['legajo']), 'categoria' => strtoupper(self::limpio($f['categoria'])),
				'cargo' => $cargo, 'dedicacion' => $ded, 'activo' => $activo);
		}
		foreach ($opciones as $k => $o) {
			$opciones[$k]['descripcion'] = $o['docente'] . ' (' . $o['categoria'] . ')' . ($o['activo'] ? '' : ' - baja');
		}
		uasort($opciones, function ($a, $b) {
			if ($a['activo'] !== $b['activo']) {
				return $a['activo'] ? -1 : 1;
			}
			return strcmp($a['descripcion'], $b['descripcion']);
		});
		return $opciones;
	}
}
