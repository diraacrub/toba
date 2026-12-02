<?php
require_once dirname(__FILE__) . '/materias_equipo.php';

/**
 * Lo que el Departamento de Estudiantes ya cargo en SIU Guarani
 * (huayca.guarani_carga, ver deploy/sql/guarani_carga.sql): que docente, con
 * que rol, en que comision. Una comision es la materia (cod_guarani) en una
 * carrera y un plan (las versiones van juntas), en un periodo.
 *
 * Lo marca deptos ("Equipos para Guarani", guarani.py) con POST /rest/guarani
 * y lo lee con GET /rest/guarani; la comparacion con el equipo vigente la hace
 * deptos. Marcar lo que ya esta marcado, o quitar lo que no esta, no hace
 * nada: se puede repetir sin miedo.
 *
 * Los textos van en LATIN1, como la base (la API REST ya convierte el JSON
 * que llega; lo que sale se pasa a UTF-8 en filas()). Archivo en ASCII.
 */
class guarani_carga
{
	const TABLA = 'huayca.guarani_carga';
	const MAX_FILAS = 3000;

	/** La clave de una persona en una comision: las columnas de la tabla, en este orden. */
	static $CLAVE = array('cod_guarani', 'cod_carrera', 'plan_guarani', 'periodo', 'legajo', 'rol');

	static function db()
	{
		return toba::db('catedras');
	}

	/**
	 * Las filas que manda deptos ({cod_guarani, cod_carrera, plan_guarani,
	 * periodo, legajo, rol, docente}) -> filas con las columnas de la tabla,
	 * sin repetidas. Codigos y periodo en mayusculas, legajo sin ceros
	 * adelante, rol como viene ('Resp', 'Aux'). Levanta
	 * InvalidArgumentException con el numero de fila si falta algo.
	 */
	static function normalizar($filas, $lista)
	{
		$salida = array();
		foreach (array_values($filas) as $i => $f) {
			if (!is_array($f)) {
				throw new InvalidArgumentException('La fila ' . ($i + 1) . " de \"$lista\" no es un objeto.");
			}
			$r = array();
			foreach (array_merge(self::$CLAVE, array('docente')) as $c) {
				$r[$c] = (isset($f[$c]) && !is_array($f[$c])) ? materias_equipo::limpio($f[$c]) : '';
			}
			foreach (array('cod_guarani', 'cod_carrera', 'periodo') as $c) {
				$r[$c] = strtoupper($r[$c]);
			}
			$r['legajo'] = ltrim(preg_replace('/[^0-9]/', '', $r['legajo']), '0');
			foreach (self::$CLAVE as $c) {
				if ($r[$c] === '') {
					throw new InvalidArgumentException('La fila ' . ($i + 1) . " de \"$lista\" no tiene $c.");
				}
				if (strlen($r[$c]) > 50) {
					throw new InvalidArgumentException('La fila ' . ($i + 1) . " de \"$lista\" tiene un $c demasiado largo.");
				}
			}
			$r['docente'] = substr($r['docente'], 0, 255);
			$salida[self::clave($r)] = $r;
		}
		return array_values($salida);
	}

	static function clave($r)
	{
		$partes = array();
		foreach (self::$CLAVE as $c) {
			$partes[] = $r[$c];
		}
		return implode("\x1f", $partes);
	}

	/** El WHERE de una persona en una comision, cargada ese anio. */
	static function donde($db, $ano, $r)
	{
		$w = array('ano_academico = ' . (int) $ano, "estado = 'cargado'");
		foreach (self::$CLAVE as $c) {
			$w[] = $c . ' = ' . $db->quote($r[$c]);
		}
		return ' WHERE ' . implode(' AND ', $w);
	}

	/**
	 * Marca como cargadas las de $cargar y como quitadas las de $quitar, en
	 * una transaccion. Devuelve array('cargadas' => cuantas se marcaron,
	 * 'quitadas' => cuantas se quitaron, 'sin_cambio' => las que ya estaban asi).
	 */
	static function aplicar($ano, $cargar, $quitar, $usuario)
	{
		$db = self::db();
		$ano = (int) $ano;
		$usuario = substr((string) $usuario, 0, 100);
		$cargadas = $quitadas = $sin_cambio = 0;
		$db->abrir_transaccion();
		try {
			// Dos pantallas marcando la misma comision a la vez: una espera a la otra.
			$db->ejecutar('LOCK TABLE ' . self::TABLA . ' IN SHARE ROW EXCLUSIVE MODE');
			foreach ($cargar as $r) {
				$ya = $db->consultar_fila('SELECT count(*) AS n FROM ' . self::TABLA . self::donde($db, $ano, $r));
				if ((int) $ya['n'] > 0) {
					$sin_cambio++;
					continue;
				}
				$columnas = array_merge(self::$CLAVE, array('docente'));
				$valores = array();
				foreach ($columnas as $c) {
					$valores[] = $db->quote($r[$c]);
				}
				$db->ejecutar('INSERT INTO ' . self::TABLA . ' (ano_academico, ' . implode(', ', $columnas)
					. ', cargado_por) VALUES (' . $ano . ', ' . implode(', ', $valores) . ', ' . $db->quote($usuario) . ')');
				$cargadas++;
			}
			foreach ($quitar as $r) {
				$n = $db->ejecutar('UPDATE ' . self::TABLA . " SET estado = 'quitado', quitado = now(), quitado_por = "
					. $db->quote($usuario) . self::donde($db, $ano, $r));
				if ((int) $n > 0) {
					$quitadas++;
				} else {
					$sin_cambio++;
				}
			}
			if ($cargadas || $quitadas) {
				$obs = 'Guarani ' . $ano . ': ' . $cargadas . ' cargadas, ' . $quitadas . ' quitadas';
				$db->ejecutar('INSERT INTO huayca.movimientos (nombre_tabla, id_tabla, fecha_movimiento, tipo_movimiento,
					usuario_movimiento, observaciones, estado_mov) VALUES (' . $db->quote('guarani_carga') . ', ' . $ano
					. ', now(), ' . $db->quote('Guarani') . ', ' . $db->quote($usuario) . ', ' . $db->quote($obs) . ', NULL)');
			}
			$db->cerrar_transaccion();
		} catch (Exception $e) {
			$db->abortar_transaccion();
			toba::logger()->error('GUARANI ' . $ano . ': ' . $e->getMessage());
			throw $e;
		}
		return array('cargadas' => $cargadas, 'quitadas' => $quitadas, 'sin_cambio' => $sin_cambio);
	}

	/**
	 * Las cargadas de ese anio, en UTF-8: {ano_academico, cod_guarani,
	 * cod_carrera, plan_guarani, periodo, legajo, rol, docente, cargado
	 * (AAAA-MM-DD HH:MM:SS), cargado_por}.
	 */
	static function filas($ano)
	{
		$filas = self::db()->consultar('SELECT * FROM ' . self::TABLA . ' WHERE ano_academico = ' . (int) $ano
			. " AND estado = 'cargado' ORDER BY cod_carrera, cod_guarani, periodo, rol, docente");
		$salida = array();
		foreach ($filas as $f) {
			$r = array('ano_academico' => (int) $f['ano_academico']);
			foreach (array_merge(self::$CLAVE, array('docente', 'cargado_por')) as $c) {
				$r[$c] = mb_convert_encoding((string) $f[$c], 'UTF-8', 'ISO-8859-1');
			}
			$r['cargado'] = substr((string) $f['cargado'], 0, 19);
			$salida[] = $r;
		}
		return $salida;
	}
}
