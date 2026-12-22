<?php
/**
 * Formularios del sitio (Contacto y Boletín).
 *
 * POST /?rest_route=/ckoido/v1/formulario
 *   1. Valida y frena abusos.
 *   2. Guarda el envío en el panel (menú «Mensajes»): nunca se pierde aunque el correo falle.
 *   3. Avisa por correo a las direcciones de «Mensajes → Ajustes».
 *
 * El correo sale por SMTP. Los datos se cargan en Dokploy → Environment (CKOIDO_SMTP_HOST, _PUERTO, _USUARIO,
 * _CLAVE) y el arranque los pasa a wp-config.php. Sin esos datos no se intenta mandar nada: solo se guarda.
 */

defined( 'ABSPATH' ) || exit;

const CKOIDO_TIPO     = 'ckoido_mensaje';
const CKOIDO_CORREOS  = 'ckoido_correos';
const CKOIDO_DESTINOS = "info@ckoido.com\nckoidoventas@gmail.com";

/** Correos que reciben los avisos. */
function ckoido_destinos(): array {
	$lista = preg_split( '/[\s,;]+/', (string) get_option( CKOIDO_CORREOS, CKOIDO_DESTINOS ) );
	return array_values( array_unique( array_filter( $lista, 'is_email' ) ) );
}
function ckoido_smtp_listo(): bool {
	foreach ( array( 'HOST', 'USUARIO', 'CLAVE' ) as $c ) {
		if ( ! defined( "CKOIDO_SMTP_$c" ) || '' === (string) constant( "CKOIDO_SMTP_$c" ) ) {
			return false;
		}
	}
	return true;
}

// ---------- envío por SMTP ----------
add_action(
	'phpmailer_init',
	function ( $m ) {
		if ( ! ckoido_smtp_listo() ) {
			return;
		}
		$puerto = defined( 'CKOIDO_SMTP_PUERTO' ) ? (int) CKOIDO_SMTP_PUERTO : 465;
		$m->isSMTP();
		$m->Host       = CKOIDO_SMTP_HOST;
		$m->Port       = $puerto ?: 465;
		$m->SMTPAuth   = true;
		$m->Username   = CKOIDO_SMTP_USUARIO;
		$m->Password   = CKOIDO_SMTP_CLAVE;
		$m->SMTPSecure = 465 === $m->Port ? 'ssl' : 'tls';
		$m->Timeout    = 15;
		$m->setFrom( CKOIDO_SMTP_USUARIO, 'CK Oído', false );
	}
);
/** Manda el aviso. Devuelve «enviado», «sin configurar» o «falló». */
function ckoido_avisar( string $asunto, string $cuerpo, string $responder = '' ): string {
	$destinos = ckoido_destinos();
	if ( ! ckoido_smtp_listo() || ! $destinos ) {
		return 'sin configurar';
	}
	$cabeceras = is_email( $responder ) ? array( 'Reply-To: ' . $responder ) : array();
	return wp_mail( $destinos, $asunto, $cuerpo, $cabeceras ) ? 'enviado' : 'falló';
}

// ---------- dónde se guardan ----------
add_action(
	'init',
	function () {
		register_post_type(
			CKOIDO_TIPO,
			array(
				'labels'              => array(
					'name'               => 'Mensajes',
					'singular_name'      => 'Mensaje',
					'edit_item'          => 'Mensaje recibido',
					'search_items'       => 'Buscar mensajes',
					'not_found'          => 'Todavía no hay mensajes.',
					'not_found_in_trash' => 'No hay mensajes en la papelera.',
				),
				'public'              => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_rest'        => false, // datos personales: nunca en la API
				'menu_icon'           => 'dashicons-email-alt',
				'menu_position'       => 6,
				'supports'            => array( 'title' ),
				// Solo quien administra o edita el sitio ve los mensajes; nadie los crea a mano.
				'capabilities'        => array_merge(
					array_fill_keys(
						array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' ),
						'edit_others_posts'
					),
					array( 'create_posts' => 'do_not_allow' )
				),
				'map_meta_cap'        => true,
			)
		);
	}
);
const CKOIDO_CAMPOS = array(
	'formulario' => 'Formulario',
	'nombre'     => 'Nombre',
	'apellidos'  => 'Apellidos',
	'email'      => 'Correo',
	'telefono'   => 'Teléfono',
	'mensaje'    => 'Mensaje',
	'aviso'      => 'Aviso por correo',
);
add_filter(
	'manage_' . CKOIDO_TIPO . '_posts_columns',
	fn() => array(
		'cb'         => '<input type="checkbox">',
		'title'      => 'De',
		'formulario' => 'Formulario',
		'email'      => 'Correo',
		'telefono'   => 'Teléfono',
		'aviso'      => 'Aviso por correo',
		'date'       => 'Fecha',
	)
);
add_action(
	'manage_' . CKOIDO_TIPO . '_posts_custom_column',
	fn( $col, $id ) => print( esc_html( (string) get_post_meta( $id, "_ckoido_$col", true ) ) ),
	10,
	2
);
add_action(
	'add_meta_boxes_' . CKOIDO_TIPO,
	fn() => add_meta_box(
		'ckoido_datos',
		'Datos del mensaje',
		function ( WP_Post $post ) {
			echo '<table class="form-table">';
			foreach ( CKOIDO_CAMPOS as $clave => $etiqueta ) {
				$v = (string) get_post_meta( $post->ID, "_ckoido_$clave", true );
				if ( '' === $v ) {
					continue;
				}
				$html = 'email' === $clave ? '<a href="mailto:' . esc_attr( $v ) . '">' . esc_html( $v ) . '</a>' : nl2br( esc_html( $v ) );
				echo '<tr><th>' . esc_html( $etiqueta ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</table>';
		},
		CKOIDO_TIPO,
		'normal',
		'high'
	)
);

// ---------- recibir ----------
add_action(
	'rest_api_init',
	fn() => register_rest_route(
		'ckoido/v1',
		'/formulario',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => 'ckoido_recibir',
		)
	)
);
/** Conexión de la persona (Cloudflare y Traefik van delante: REMOTE_ADDR es siempre el del proxy). */
function ckoido_ip(): string {
	return sanitize_text_field( (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
}
/** Suma uno al contador y dice si se pasó del máximo por hora. */
function ckoido_demasiados( string $clave, int $maximo ): bool {
	$clave = 'ckoido_n_' . md5( $clave . gmdate( 'YmdH' ) );
	$n     = (int) get_transient( $clave );
	set_transient( $clave, $n + 1, HOUR_IN_SECONDS );
	return $n >= $maximo;
}
function ckoido_recibir( WP_REST_Request $req ) {
	// Campo trampa: las personas no lo ven. Si viene lleno es un robot: se contesta «ok» sin guardar nada.
	if ( '' !== trim( (string) $req->get_param( 'sitio_web' ) ) ) {
		return array( 'ok' => true );
	}
	$texto   = fn( string $c, int $max ) => mb_substr( sanitize_text_field( (string) $req->get_param( $c ) ), 0, $max );
	$boletin = 'Boletín' === (string) $req->get_param( 'formulario' );
	$d       = array(
		'formulario' => $boletin ? 'Boletín' : 'Contacto',
		'nombre'     => $boletin ? '' : $texto( 'nombre', 100 ),
		'apellidos'  => $boletin ? '' : $texto( 'apellidos', 100 ),
		'email'      => sanitize_email( (string) $req->get_param( 'email' ) ),
		'telefono'   => $boletin ? '' : $texto( 'telefono', 30 ),
		'mensaje'    => $boletin ? '' : mb_substr( sanitize_textarea_field( (string) $req->get_param( 'mensaje' ) ), 0, 5000 ),
	);
	if ( ! is_email( $d['email'] ) ) {
		return new WP_Error( 'datos', 'Revise el correo electrónico.', array( 'status' => 400 ) );
	}
	if ( ! $boletin && ( '' === $d['nombre'] || '' === $d['mensaje'] ) ) {
		return new WP_Error( 'datos', 'Complete el nombre y el mensaje.', array( 'status' => 400 ) );
	}
	if ( ckoido_demasiados( ckoido_ip(), 6 ) || ckoido_demasiados( 'todos', 120 ) ) {
		return new WP_Error( 'muchos', 'Recibimos varios envíos seguidos. Intente de nuevo más tarde.', array( 'status' => 429 ) );
	}
	// Una persona que ya está en el boletín no se guarda dos veces.
	if ( $boletin && get_posts(
		array(
			'post_type'   => CKOIDO_TIPO,
			'post_status' => 'private',
			'fields'      => 'ids',
			'numberposts' => 1,
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array( 'key' => '_ckoido_formulario', 'value' => 'Boletín' ),
				array( 'key' => '_ckoido_email', 'value' => $d['email'] ),
			),
		)
	) ) {
		return array( 'ok' => true );
	}

	$quien = trim( $d['nombre'] . ' ' . $d['apellidos'] ) ?: $d['email'];
	$meta  = array();
	foreach ( $d as $clave => $v ) {
		$meta[ "_ckoido_$clave" ] = $v;
	}
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'   => CKOIDO_TIPO,
				'post_status' => 'private',
				'post_title'  => $quien,
				'meta_input'  => $meta,
			)
		)
	);
	if ( ! $id ) {
		return new WP_Error( 'guardar', 'No se pudo guardar el mensaje.', array( 'status' => 500 ) );
	}
	$lineas = array();
	foreach ( $d as $clave => $v ) {
		if ( '' !== $v ) {
			$lineas[] = CKOIDO_CAMPOS[ $clave ] . ': ' . ( 'mensaje' === $clave ? "\n$v" : $v );
		}
	}
	$asunto = $boletin ? 'Nueva suscripción al boletín de CK Oído' : "Nuevo mensaje del sitio de CK Oído: $quien";
	update_post_meta( $id, '_ckoido_aviso', ckoido_avisar( $asunto, implode( "\n", $lineas ), $d['email'] ) );
	return array( 'ok' => true );
}

// ---------- Mensajes → Ajustes ----------
add_action(
	'admin_init',
	fn() => register_setting(
		'ckoido_formularios',
		CKOIDO_CORREOS,
		array(
			'type'              => 'string',
			'default'           => CKOIDO_DESTINOS,
			'sanitize_callback' => fn( $v ) => implode( "\n", array_filter( preg_split( '/[\s,;]+/', (string) $v ), 'is_email' ) ),
		)
	)
);
add_action(
	'admin_menu',
	fn() => add_submenu_page( 'edit.php?post_type=' . CKOIDO_TIPO, 'Ajustes de los formularios', 'Ajustes', 'manage_options', 'ckoido-formularios', 'ckoido_pantalla' )
);
function ckoido_pantalla(): void {
	echo '<div class="wrap"><h1>Ajustes de los formularios</h1>';
	settings_errors();
	$prueba = sanitize_text_field( wp_unslash( $_GET['prueba'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( '' !== $prueba ) {
		printf( '<div class="notice notice-%s"><p>Correo de prueba: <strong>%s</strong>.</p></div>', 'enviado' === $prueba ? 'success' : 'error', esc_html( $prueba ) );
	}
	printf(
		'<p>Envío de correos: <strong>%s</strong></p>',
		ckoido_smtp_listo() ? 'configurado (sale desde ' . esc_html( CKOIDO_SMTP_USUARIO ) . ')' : 'sin configurar. Los mensajes se guardan aquí, pero todavía no llegan por correo'
	);
	echo '<form method="post" action="options.php">';
	settings_fields( 'ckoido_formularios' );
	printf(
		'<p><label for="ckoido_correos">Correos que reciben los mensajes (uno por línea)</label></p><textarea id="ckoido_correos" name="%s" rows="4" cols="50">%s</textarea>',
		esc_attr( CKOIDO_CORREOS ),
		esc_textarea( implode( "\n", ckoido_destinos() ) )
	);
	submit_button( 'Guardar' );
	echo '</form>';
	printf(
		'<form method="post" action="%s"><input type="hidden" name="action" value="ckoido_prueba">%s<button class="button"%s>Enviar un correo de prueba</button></form></div>',
		esc_url( admin_url( 'admin-post.php' ) ),
		wp_nonce_field( 'ckoido_prueba', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput
		ckoido_smtp_listo() ? '' : ' disabled'
	);
}
add_action(
	'admin_post_ckoido_prueba',
	function () {
		check_admin_referer( 'ckoido_prueba' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sin permiso.' );
		}
		$r = ckoido_avisar( 'Prueba del formulario de CK Oído', 'Si recibió este correo, los avisos del sitio funcionan.' );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . CKOIDO_TIPO . '&page=ckoido-formularios&prueba=' . rawurlencode( $r ) ) );
		exit;
	}
);
