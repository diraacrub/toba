<?php
/**
 * Salida HTML propia de catedras: el tema y el pie institucional.
 *
 * Toba arma cada pagina con los componentes de toba::output() (un "manejador de
 * salida"). Aca se registra una fabrica que reemplaza dos; el resto sigue con
 * los de Toba. La registra catedras_contexto_ejecucion::conf__inicial().
 * toba_editor no la usa (Toba fuerza sus propios componentes para el editor).
 *
 * - PaginaBasica (el <head> de todas las paginas, login incluido): enlaza
 *   www/css/huayca.css con ?v=<fecha del archivo>. Antes lo traia un @import
 *   desde css/toba.css, pero Toba enlaza ese archivo siempre con ?av=3.4.6 y el
 *   servidor no manda Cache-Control: el navegador seguia con el CSS viejo
 *   despues de un deploy. Asi cada cambio de huayca.css es una URL nueva.
 *   El favicon (www/img/favicon.ico), igual: Toba lo enlaza con ?av=1.0.0 y los
 *   navegadores guardan aparte el "no hay icono" de cuando no existia.
 * - PaginaNormal (las operaciones con menu): el pie, a continuacion del
 *   contenido (getPostContenido); el getFooterHtml() de Toba se imprime despues
 *   de </body>, fuera del documento.
 *
 * - Tambien en el <head>: www/js/catedras_pestanas.js, una celda de memoria por
 *   pestana (ver catedras_celdas).
 *
 * Estilos: www/css/huayca.css, seccion "Pie". Archivo en ASCII: los acentos van
 * como entidades HTML.
 */

use SIU\InterfacesManejadorSalidaToba\IFactory;
use SIU\ManejadorSalidaToba\Componentes\TiposPagina\toba_tp_normal as siu_tp_normal;
use SIU\ManejadorSalidaToba\Componentes\TiposPagina\toba_tp_basico as siu_tp_basico;

class catedras_salida
{
	static function registrar()
	{
		toba::output()->registrarServicio(new catedras_factory_salida());
	}

	/** <link> al tema, versionado por la fecha del archivo */
	static function link_tema()
	{
		$archivo = __DIR__ . '/../../www/css/huayca.css';
		$v = is_file($archivo) ? filemtime($archivo) : 0;
		$url = toba::escaper()->escapeHtmlAttr(toba_recurso::url_proyecto() . "/css/huayca.css?v=$v");
		return "<link rel='stylesheet' type='text/css' media='screen' href='$url'/>\n";
	}

	/**
	 * <script> que le da a cada pestana su celda de memoria de Toba
	 * (www/js/catedras_pestanas.js), versionado por la fecha del archivo. Solo
	 * con sesion iniciada: el login y la vuelta de Keycloak no lo necesitan.
	 */
	static function script_pestanas()
	{
		if (! toba::manejador_sesiones()->existe_usuario_activo()) {
			return '';
		}
		$archivo = __DIR__ . '/../../www/js/catedras_pestanas.js';
		$v = is_file($archivo) ? filemtime($archivo) : 0;
		$url = toba::escaper()->escapeHtmlAttr(toba_recurso::url_proyecto() . "/js/catedras_pestanas.js?v=$v");
		return "<script type='text/javascript' src='$url'></script>\n";
	}

	/** La URL del favicon, versionada por la fecha del archivo */
	static function url_favicon()
	{
		$archivo = __DIR__ . '/../../www/img/favicon.ico';
		$v = is_file($archivo) ? filemtime($archivo) : 0;
		return toba_recurso::url_proyecto() . "/img/favicon.ico?v=$v";
	}

	/** El pie, tambien lo usa la pantalla de login */
	static function pie_html()
	{
		$logo = toba::escaper()->escapeHtmlAttr(toba_recurso::imagen_proyecto('unco-bariloche.png'));
		return "<footer class='hy-pie'><div class='hy-pie-col'>"
			. "<div class='hy-pie-inst'>"
			. "<img src='$logo' alt='UNCo Bariloche' width='139' height='56'>"
			. "<p><strong>Centro Regional Universitario Bariloche</strong><br>Universidad Nacional del Comahue</p>"
			. "</div>"
			. "<p class='hy-pie-app'><strong>huayca/c&aacute;tedras</strong><br>"
			. "Plataforma de programas, planificaciones e informes del Centro Regional Universitario Bariloche</p>"
			. "</div></footer>";
	}
}

/**
 * La fabrica: solo los metodos de IFactory. Toba llama a TODOS sus metodos al
 * registrarla (los que devuelven null quedan con el componente de Toba), asi
 * que aca no puede haber ningun otro metodo.
 */
class catedras_factory_salida implements IFactory
{
	function getProvider() { return 'catedras'; }

	function getPaginaBasica() { return 'catedras_tp_basico_salida'; }
	function getPaginaNormal() { return 'catedras_tp_normal_salida'; }

	// El resto: null = sigue el de Toba
	function getPaginaTitulo() { return null; }
	function getPaginaPopup() { return null; }
	function getPaginaLogon() { return null; }
	function getMenu() { return null; }
	function getElementoInterfaz() { return null; }
	function getPantalla() { return null; }
	function getCuadro() { return null; }
	function getCuadroSalidaHtml() { return null; }
	function getFiltro() { return null; }
	function getFormulario() { return null; }
	function getFormularioMl() { return null; }
	function getEventoUsuario() { return null; }
	function getEventoTab() { return null; }
	function getInputsForm() { return null; }
	function getFiltroColumnas() { return null; }
}

class catedras_tp_basico_salida extends siu_tp_basico
{
	// Despues de los CSS de Toba y del proyecto (css/toba.css): el tema les gana.
	// El favicon que enlaza Toba (?av=...) se cambia por el versionado.
	public function getPlantillasCss()
	{
		$favicon = toba::escaper()->escapeHtmlAttr(catedras_salida::url_favicon());
		$salida = preg_replace('/href="[^"]*favicon\.ico[^"]*"/', 'href="' . $favicon . '"', parent::getPlantillasCss());
		return $salida . catedras_salida::link_tema() . catedras_salida::script_pestanas();
	}
}

class catedras_tp_normal_salida extends siu_tp_normal
{
	public function getPostContenido()
	{
		return parent::getPostContenido() . catedras_salida::pie_html();
	}
}
