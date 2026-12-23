<?php
/**
 * No caching for the Armory's API.
 *
 * The host's page cache keys a GET on its address alone: it ignores the
 * Authorization header and kept the public answers for a long time. An
 * administrator opened sign-up, and every page went on being told the old
 * value. Anything this API says can change the moment someone saves, so
 * every answer under it says not to be stored.
 *
 * @package Platform_CLE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Marks the plugin's REST responses as not to be cached.
 *
 * @param WP_HTTP_Response $response Response.
 * @param WP_REST_Server   $server   Server.
 * @param WP_REST_Request  $request  Request.
 * @return WP_HTTP_Response
 */
function pcle_rest_no_cache( $response, $server, $request ) {
	if ( str_starts_with( $request->get_route(), '/platform-cle/v1' ) ) {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
	}

	return $response;
}
add_filter( 'rest_post_dispatch', 'pcle_rest_no_cache', 10, 3 );
