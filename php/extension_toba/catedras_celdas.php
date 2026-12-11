<?php
/**
 * Celdas de memoria de Toba por pestana: el lado del servidor.
 *
 * www/js/catedras_pestanas.js le da a cada pestana su celda (?tcm=...), para que
 * dos pestanas no se pisen la operacion en curso. Cada celda guarda en la sesion
 * el estado de su operacion (una planificacion cargada pesa decenas de KB), y
 * PHP lee y escribe la sesion entera en cada pedido: sin limite, cada pestana
 * abierta en el dia agrandaria la sesion y haria mas lento todo.
 *
 * podar() corre al final de cada pedido (catedras_contexto_ejecucion::conf__final):
 *  - anota cuando se uso la celda actual y cuanto pesa (serializada);
 *  - conserva las mas recientes mientras no pasen de MAX_CELDAS ni de MAX_BYTES
 *    en total; las MIN_CELDAS ultimas usadas quedan siempre (y la actual);
 *  - las demas se borran y se recuerdan un rato en PODADAS.
 * Si despues llega un pedido de una celda borrada (una pestana que quedo abierta
 * mucho tiempo sin usar), aviso_celda_podada() lo dice en pantalla en vez de que
 * Toba descarte el formulario en silencio.
 *
 * Medido en local (12/2026): (de)serializar y leer/escribir 3 MB de sesion lleva
 * ~6 ms por pedido; 2 MB alcanza para ~5 pestanas editando planificaciones a la vez.
 *
 * Solo se mide la celda del pedido: las otras no cambiaron (una celda solo la
 * modifica un pedido de su pestana), asi que su tamano anotado sigue valiendo.
 *
 * Archivo en ASCII: los acentos van como \xNN (latin1, como el resto de Toba).
 */
class catedras_celdas
{
	const MAX_CELDAS = 8;
	const MAX_BYTES = 2097152;	// 2 MB entre todas las celdas (una planificacion en edicion: ~200 KB)
	const MIN_CELDAS = 2;
	const MAX_PODADAS = 30;
	const PODADA_VIGENCIA = 86400;	// se avisa hasta un dia despues

	const USO = '__catedras_uso';
	const PODADAS = '__catedras_podadas';

	/** Claves del segmento de memoria que no son celdas */
	private static function es_celda($id)
	{
		return is_string($id) && $id !== '' && $id !== '__toba__global_proyecto'
			&& $id !== self::USO && $id !== self::PODADAS;
	}

	static function podar()
	{
		try {
			if (! toba::manejador_sesiones()->existe_sesion_activa()) {
				return;
			}
			$actual = toba::memoria()->get_celda_memoria_actual_id();
			if (! self::es_celda($actual)) {
				return;
			}
			$seg =& toba::manejador_sesiones()->segmento_memoria_proyecto();
			$uso = (isset($seg[self::USO]) && is_array($seg[self::USO])) ? $seg[self::USO] : array();

			// Celdas que hay; las que no tienen marca (de antes de esto) cuentan como viejas
			$hay = array();
			foreach (array_keys($seg) as $id) {
				if (self::es_celda($id)) {
					$hay[$id] = isset($uso[$id]) ? $uso[$id] : array('t' => 0, 'b' => strlen(serialize($seg[$id])));
				}
			}
			$hay[$actual] = array('t' => microtime(true), 'b' => isset($seg[$actual]) ? strlen(serialize($seg[$actual])) : 0);

			// Las mas recientes primero
			uasort($hay, function ($a, $b) {
				return $b['t'] <=> $a['t'];
			});
			$podadas = (isset($seg[self::PODADAS]) && is_array($seg[self::PODADAS])) ? $seg[self::PODADAS] : array();
			$total = 0;
			$n = 0;
			$borradas = array();
			foreach ($hay as $id => $dato) {
				$n++;
				$total += $dato['b'];
				$sobra = $n > self::MAX_CELDAS || $total > self::MAX_BYTES;
				if ($sobra && $n > self::MIN_CELDAS && $id !== $actual) {
					unset($seg[$id], $hay[$id]);
					$total -= $dato['b'];
					$n--;
					$podadas[$id] = time();
					$borradas[] = $id;
				}
			}
			unset($podadas[$actual]);
			// Avisos de celdas borradas: los ultimos, y no para siempre
			arsort($podadas);
			$podadas = array_slice(array_filter($podadas, function ($t) {
				return $t > time() - catedras_celdas::PODADA_VIGENCIA;
			}), 0, self::MAX_PODADAS, true);

			$seg[self::USO] = $hay;
			$seg[self::PODADAS] = $podadas;
			if (! empty($borradas)) {
				toba::logger()->info('CELDAS: se borraron ' . implode(', ', $borradas) . " (quedan $n, $total bytes)");
			}
			toba::logger()->debug("CELDAS: actual $actual, $n celdas, $total bytes");
		} catch (Exception $e) {
			// Nunca romper el pedido por esto
			toba::logger()->error('CELDAS: no se pudo podar: ' . $e->getMessage());
		}
	}

	/**
	 * Si el pedido viene de una pestana cuya celda se borro, lo dice: la
	 * operacion empieza de cero y lo que se mando no se pudo guardar.
	 */
	static function aviso_celda_podada()
	{
		try {
			$tcm = isset($_GET[apex_hilo_qs_celda_memoria]) ? (string) $_GET[apex_hilo_qs_celda_memoria] : '';
			if (! self::es_celda($tcm) || ! toba::manejador_sesiones()->existe_sesion_activa()) {
				return;
			}
			$seg =& toba::manejador_sesiones()->segmento_memoria_proyecto();
			// Toba ya creo la celda (vacia) para este pedido: lo que dice si se
			// borro es que siga en PODADAS sin haberse vuelto a usar
			if (empty($seg[self::PODADAS][$tcm]) || isset($seg[self::USO][$tcm])) {
				return;
			}
			unset($seg[self::PODADAS][$tcm]);
			if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
				toba::notificacion()->warning(
					"Esta pesta\xf1a de C\xe1tedras estuvo mucho tiempo sin usarse mientras hab\xeda otras abiertas, "
					. "y su trabajo en curso se cerr\xf3 para no sobrecargar el sistema. "
					. "<b>Lo que acab\xe1s de enviar no se guard\xf3.</b> "
					. "Volv\xe9 a abrir la operaci\xf3n y carg\xe1 de nuevo los cambios.");
			}
		} catch (Exception $e) {
			toba::logger()->error('CELDAS: no se pudo revisar la celda: ' . $e->getMessage());
		}
	}
}
