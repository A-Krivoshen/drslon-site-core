<?php
/**
 * Pinned HTTP fetch. Redirects are followed by the caller, one hop at a time.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @param list<string>        $ips
 * @param list<string>        $headers
 * @return array{ok: bool, code: int, time_ms: int, location: string, headers: array<string, string>, body: string, http_version: string, error: string}
 */
function krv_tools_http_request( string $url, string $host, array $ips, array $headers = array(), int $timeout = 8, int $max_body = 700000 ): array {
	$empty = array(
		'ok'           => false,
		'code'         => 0,
		'time_ms'      => 0,
		'location'     => '',
		'headers'      => array(),
		'body'         => '',
		'http_version' => '',
		'error'        => 'Не удалось открыть адрес.',
	);

	if ( ! function_exists( 'curl_init' ) ) {
		$empty['error'] = 'На сервере нет расширения curl.';
		return $empty;
	}

	$pin = '';
	foreach ( $ips as $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$pin = $ip;
			break;
		}
	}
	if ( $pin === '' && isset( $ips[0] ) ) {
		$pin = (string) $ips[0];
	}

	$ch = curl_init( $url );
	if ( $ch === false ) {
		return $empty;
	}

	$header_lines = array();
	$body         = '';
	$started      = microtime( true );

	$opts = array(
		CURLOPT_RETURNTRANSFER => false,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => $timeout,
		CURLOPT_CONNECTTIMEOUT => 4,
		CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_SSL_VERIFYHOST => 2,
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
		CURLOPT_HTTPHEADER     => array_merge(
			array( 'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8' ),
			$headers
		),
		CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$header_lines ): int {
			$header_lines[] = trim( $line );
			return strlen( $line );
		},
		CURLOPT_WRITEFUNCTION  => static function ( $curl, string $chunk ) use ( &$body, $max_body ): int {
			$remain = $max_body - strlen( $body );
			if ( $remain <= 0 ) {
				return 0;
			}
			if ( strlen( $chunk ) > $remain ) {
				$body .= substr( $chunk, 0, $remain );
				return 0;
			}
			$body .= $chunk;
			return strlen( $chunk );
		},
	);
	if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
		$opts[ CURLOPT_PROTOCOLS ] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
	}
	if ( defined( 'CURL_HTTP_VERSION_2TLS' ) ) {
		$opts[ CURLOPT_HTTP_VERSION ] = CURL_HTTP_VERSION_2TLS;
	}
	$port = (string) wp_parse_url( $url, PHP_URL_SCHEME ) === 'https' ? 443 : 80;
	if ( $pin !== '' ) {
		$opts[ CURLOPT_RESOLVE ] = array( $host . ':' . $port . ':' . $pin );
	}

	curl_setopt_array( $ch, $opts );
	curl_exec( $ch );
	$errno = curl_errno( $ch );
	$code  = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$ver   = (int) curl_getinfo( $ch, CURLINFO_HTTP_VERSION );
	curl_close( $ch );

	$time = (int) round( ( microtime( true ) - $started ) * 1000 );
	$parsed = krv_tools_header_map( $header_lines );
	$version = '';
	if ( $ver === 3 || $ver === 4 || $ver === 5 ) {
		$version = 'HTTP/2';
	} elseif ( $ver === 30 ) {
		$version = 'HTTP/3';
	} elseif ( $ver === 2 ) {
		$version = 'HTTP/1.1';
	} elseif ( $ver === 1 ) {
		$version = 'HTTP/1.0';
	}

	$aborted_on_limit = $errno === 23 && $body !== '';
	if ( $errno !== 0 && ! $aborted_on_limit && $code === 0 ) {
		$empty['time_ms'] = $time;
		return $empty;
	}

	return array(
		'ok'           => $code >= 200 && $code < 400,
		'code'         => $code,
		'time_ms'      => $time,
		'location'     => (string) ( $parsed['location'] ?? '' ),
		'headers'      => $parsed,
		'body'         => $body,
		'http_version' => $version,
		'error'        => '',
	);
}

/**
 * @param list<string> $lines
 * @return array<string, string>
 */
function krv_tools_header_map( array $lines ): array {
	$map = array();
	foreach ( $lines as $line ) {
		if ( strpos( $line, ':' ) === false ) {
			continue;
		}
		list( $name, $value ) = explode( ':', $line, 2 );
		$map[ strtolower( trim( $name ) ) ] = trim( $value );
	}
	return $map;
}

function krv_tools_resolve_location( string $location, string $base ): string {
	$location = trim( $location );
	if ( $location === '' ) {
		return $base;
	}
	if ( preg_match( '#^https?://#i', $location ) ) {
		return $location;
	}
	$parts = wp_parse_url( $base );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return $location;
	}
	$origin = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'];
	if ( isset( $parts['port'] ) ) {
		$origin .= ':' . (int) $parts['port'];
	}
	if ( strpos( $location, '/' ) === 0 ) {
		return $origin . $location;
	}
	$path = (string) ( $parts['path'] ?? '/' );
	$dir  = rtrim( str_replace( '\\', '/', dirname( $path ) ), '/' );
	return $origin . $dir . '/' . $location;
}

/**
 * @param list<string> $own
 * @return array{ok: bool, error: string, blocked: bool, chain: list<array<string, mixed>>, final: ?array<string, mixed>}
 */
function krv_tools_fetch_chain( string $url, array $own, int $max_hops = 5 ): array {
	$chain   = array();
	$current = $url;
	$final   = null;

	for ( $hop = 0; $hop < $max_hops; $hop++ ) {
		$assess = krv_tools_assess_url( $current, $own );
		if ( ! $assess['ok'] ) {
			return array(
				'ok'      => false,
				'error'   => 'Редирект уводит на адрес, который я не открываю.',
				'blocked' => true,
				'chain'   => $chain,
				'final'   => null,
			);
		}
		$response = krv_tools_http_request( $assess['url'], $assess['host'], $assess['ips'] );
		$chain[]  = array(
			'url'          => $assess['url'],
			'code'         => $response['code'],
			'time_ms'      => $response['time_ms'],
			'http_version' => $response['http_version'],
			'encoding'     => (string) ( $response['headers']['content-encoding'] ?? '' ),
		);
		$final = $response;
		$code  = (int) $response['code'];
		if ( $code >= 300 && $code < 400 && $response['location'] !== '' ) {
			$current = krv_tools_resolve_location( $response['location'], $assess['url'] );
			continue;
		}
		break;
	}

	return array(
		'ok'      => $final !== null && (int) $final['code'] > 0,
		'error'   => $final && (int) $final['code'] === 0 ? 'Сайт не ответил.' : '',
		'blocked' => false,
		'chain'   => $chain,
		'final'   => $final,
	);
}
