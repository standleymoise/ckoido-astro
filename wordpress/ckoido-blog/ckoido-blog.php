<?php
/**
 * Plugin Name: CK Oído – Blog y formularios del sitio
 * Description: Une este WordPress con el sitio de CK Oído (Astro). Al publicar, editar o quitar un artículo, el sitio se actualiza solo. Recibe los formularios de Contacto y Boletín (menú «Mensajes»). WordPress queda solo como panel: las visitas van siempre al sitio.
 * Version: 1.1.1
 * Requires PHP: 8.0
 *
 * El aviso de publicación (webhook de Dokploy) se carga desde Dokploy con la variable
 * WP_WEBHOOK_PUBLICAR; el arranque la guarda en la opción «ckoido_webhook». No se muestra en el panel.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/formularios.php';

const CKOIDO_EVENTO = 'ckoido_publicar';

/** Dirección del sitio público: la de WordPress sin la carpeta /wp. */
function ckoido_sitio( string $ruta = '/' ): string {
	return preg_replace( '~/wp/?$~', '', home_url() ) . $ruta;
}

// ---------- WordPress solo como panel ----------
// «Ver entrada» y los enlaces de la API apuntan al artículo en el sitio.
add_filter(
	'post_link',
	fn( $url, $post ) => 'publish' === $post->post_status && $post->post_name ? ckoido_sitio( '/blog/' . $post->post_name . '/' ) : $url,
	10,
	2
);
// Quien entra a /wp pasa al sitio, con o sin sesión; el panel (/wp/wp-admin) no se toca.
add_action(
	'template_redirect',
	function () {
		// Con la sesión abierta también se redirige; solo queda la vista previa de borradores.
		if ( is_user_logged_in() && ( is_preview() || is_customize_preview() ) ) {
			return;
		}
		nocache_headers();
		$destino = is_singular( 'post' ) ? get_permalink() : ckoido_sitio( is_home() || is_archive() || is_feed() ? '/blog/' : '/' );
		wp_redirect( is_front_page() ? ckoido_sitio() : $destino, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	},
	0
);
// Nada de WordPress aparece en Google.
add_filter( 'wp_robots', 'wp_robots_no_robots' );
add_filter(
	'rest_post_dispatch',
	function ( $respuesta ) {
		$respuesta->header( 'X-Robots-Tag', 'noindex' );
		return $respuesta;
	}
);
// La lista de usuarios no es pública.
add_filter(
	'rest_endpoints',
	function ( array $rutas ): array {
		if ( ! is_user_logged_in() ) {
			foreach ( array_keys( $rutas ) as $ruta ) {
				if ( str_starts_with( $ruta, '/wp/v2/users' ) ) {
					unset( $rutas[ $ruta ] );
				}
			}
		}
		return $rutas;
	}
);
// Los artículos no llevan comentarios en el sitio.
add_filter( 'comments_open', '__return_false' );

// ---------- actualizar el sitio al publicar ----------
// Se avisa enseguida; si ya se avisó hace menos de un minuto, queda un aviso más para dentro de un minuto
// (así varios cambios seguidos no construyen el sitio diez veces).
function ckoido_programar(): void {
	if ( get_transient( 'ckoido_hace_poco' ) ) {
		if ( ! wp_next_scheduled( CKOIDO_EVENTO ) ) {
			wp_schedule_single_event( time() + 60, CKOIDO_EVENTO );
		}
		return;
	}
	set_transient( 'ckoido_hace_poco', 1, 60 );
	ckoido_publicar();
}
function ckoido_publicar(): void {
	$url = (string) get_option( 'ckoido_webhook', '' );
	if ( '' === $url ) {
		return;
	}
	// Dokploy acepta el aviso en el formato de GitHub (un «push» a la rama main).
	$r = wp_remote_post(
		$url,
		array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type'   => 'application/json',
				'X-GitHub-Event' => 'push',
			),
			'body'    => wp_json_encode(
				array(
					'ref'         => 'refs/heads/main',
					'head_commit' => array( 'message' => 'Blog actualizado en WordPress' ),
				)
			),
		)
	);
	update_option(
		'ckoido_ultimo_aviso',
		array(
			'cuando' => current_time( 'mysql' ),
			'codigo' => is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r ),
		),
		false
	);
}
add_action( CKOIDO_EVENTO, 'ckoido_publicar' );
add_action(
	'transition_post_status',
	function ( string $nuevo, string $viejo, WP_Post $post ) {
		if ( 'post' === $post->post_type && ( 'publish' === $nuevo || 'publish' === $viejo ) ) {
			ckoido_programar();
		}
	},
	10,
	3
);

// ---------- estado y botón «Actualizar el sitio ahora» (en Entradas) ----------
add_action(
	'admin_notices',
	function () {
		$pantalla = get_current_screen();
		if ( ! $pantalla || 'edit-post' !== $pantalla->id ) {
			return;
		}
		$u     = (array) get_option( 'ckoido_ultimo_aviso', array() );
		$bien  = $u && $u['codigo'] >= 200 && $u['codigo'] < 300;
		$texto = ! $u ? 'Al publicar un artículo, el sitio se actualiza solo en 1 a 3 minutos.'
			: ( $bien ? 'Última actualización del sitio: ' . $u['cuando'] . '. Los cambios se ven en 1 a 3 minutos.'
			: 'El último aviso para actualizar el sitio falló (código ' . $u['codigo'] . ', ' . $u['cuando'] . ').' );
		printf(
			'<div class="notice notice-%s"><form method="post" action="%s"><p>%s <input type="hidden" name="action" value="ckoido_publicar">%s<button class="button button-small">Actualizar el sitio ahora</button></p></form></div>',
			! $u || $bien ? 'info' : 'error',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html( $texto ),
			wp_nonce_field( 'ckoido_publicar', '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput
		);
	}
);
add_action(
	'admin_post_ckoido_publicar',
	function () {
		check_admin_referer( 'ckoido_publicar' );
		if ( current_user_can( 'publish_posts' ) ) {
			ckoido_publicar();
		}
		wp_safe_redirect( admin_url( 'edit.php' ) );
		exit;
	}
);
