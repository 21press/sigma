<?php
/**
 * A strict OpenAI-compatible server for the integration tests: `php -S 127.0.0.1:<port> openai-compatible-server.php`.
 *
 * The first path segment names the preset it plays (http://127.0.0.1:<port>/mistral/v1/chat/completions). It
 * refuses with 400, as the strictest real servers do, any request Request_Shape finds fault with: empty content,
 * more than one system message, a system message that is not first, bad role order (Perplexity: strict
 * alternation), the wrong token field, a missing key. Else it answers "OK" (as JSON, or as an SSE stream when
 * the body asks for one), and GET …/models lists two models. Each request is appended to the JSON-lines file in
 * the SIGMA_STUB_LOG environment variable. Test code only: never in the release zip.
 *
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/class-request-shape.php';

use TwentyOnePress\Sigma\Tests\Support\Request_Shape;

$sigma_stub_uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
$sigma_stub_path   = (string) parse_url( $sigma_stub_uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
$sigma_stub_preset = explode( '/', trim( $sigma_stub_path, '/' ) )[0] ?? '';
$sigma_stub_raw    = (string) file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$sigma_stub_body   = json_decode( $sigma_stub_raw, true );
$sigma_stub_heads  = array_change_key_case( function_exists( 'getallheaders' ) ? (array) getallheaders() : array() );
$sigma_stub_url    = 'http://' . ( $_SERVER['HTTP_HOST'] ?? '127.0.0.1' ) . $sigma_stub_uri; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
$sigma_stub_method = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

header( 'content-type: application/json' );

if ( 'GET' === $sigma_stub_method && str_ends_with( $sigma_stub_path, '/models' ) ) {
	echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput
		array(
			'object' => 'list',
			'data'   => array(
				array(
					'id'     => 'stub-small',
					'object' => 'model',
				),
				array(
					'id'     => 'stub-large',
					'object' => 'model',
				),
			),
		)
	);
	return;
}

$sigma_stub_errors = is_array( $sigma_stub_body )
	? Request_Shape::errors(
		$sigma_stub_preset,
		array(
			'url'     => $sigma_stub_url,
			'headers' => $sigma_stub_heads,
			'body'    => $sigma_stub_body,
			'stream'  => true === ( $sigma_stub_body['stream'] ?? null ),
		)
	)
	: array( 'the body is not JSON' );

$sigma_stub_log = getenv( 'SIGMA_STUB_LOG' );
if ( $sigma_stub_log ) {
	file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$sigma_stub_log,
		json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			array(
				'preset' => $sigma_stub_preset,
				'url'    => $sigma_stub_url,
				'body'   => $sigma_stub_body,
				'errors' => $sigma_stub_errors,
			)
		) . "\n",
		FILE_APPEND | LOCK_EX
	);
}

if ( $sigma_stub_errors ) {
	http_response_code( 400 );
	echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput
		array(
			'error' => array(
				'message' => implode( '; ', $sigma_stub_errors ),
				'type'    => 'invalid_request_error',
				'code'    => 'invalid_request',
			),
		)
	);
	return;
}

$sigma_stub_model = (string) $sigma_stub_body['model'];
$sigma_stub_usage = array(
	'prompt_tokens'     => 40,
	'completion_tokens' => 1,
	'total_tokens'      => 41,
);

if ( true === ( $sigma_stub_body['stream'] ?? null ) ) {
	header( 'content-type: text/event-stream' );
	$sigma_stub_chunk = static fn( array $choice, array $extra = array() ): string => 'data: ' . json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$extra + array(
			'id'      => 'chatcmpl-stub',
			'object'  => 'chat.completion.chunk',
			'model'   => $sigma_stub_model,
			'choices' => $choice ? array( $choice ) : array(),
		)
	) . "\n\n";
	echo $sigma_stub_chunk( // phpcs:ignore WordPress.Security.EscapeOutput
		array(
			'index'         => 0,
			'delta'         => array(
				'role'    => 'assistant',
				'content' => 'OK',
			),
			'finish_reason' => null,
		)
	);
	echo $sigma_stub_chunk( // phpcs:ignore WordPress.Security.EscapeOutput
		array(
			'index'         => 0,
			'delta'         => array(),
			'finish_reason' => 'stop',
		)
	);
	if ( isset( $sigma_stub_body['stream_options'] ) ) {
		echo $sigma_stub_chunk( array(), array( 'usage' => $sigma_stub_usage ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo "data: [DONE]\n\n";
	return;
}

echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput
	array(
		'id'      => 'chatcmpl-stub',
		'object'  => 'chat.completion',
		'model'   => $sigma_stub_model,
		'choices' => array(
			array(
				'index'         => 0,
				'message'       => array(
					'role'    => 'assistant',
					'content' => 'OK',
				),
				'finish_reason' => 'stop',
			),
		),
		'usage'   => $sigma_stub_usage,
	)
);
