<?php
/**
 * SSRF checks for public site lookups.
 * A hostname that resolves to this server's public address is allowed
 * (krivoshein.site must pass). A typed literal of that address is not.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

/**
 * @return list<string>
 */
function krv_tools_own_literal_ips(): array {
	$ips = array( '45.84.226.202' );
	if ( PHP_SAPI !== 'cli' && ! empty( $_SERVER['SERVER_ADDR'] ) && is_string( $_SERVER['SERVER_ADDR'] ) ) {
		$ips[] = $_SERVER['SERVER_ADDR'];
	}
	$out = array();
	foreach ( $ips as $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$out[] = $ip;
		}
	}
	return array_values( array_unique( $out ) );
}

function krv_tools_is_cgnat( string $ip ): bool {
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return false;
	}
	$long = ip2long( $ip );
	if ( $long === false ) {
		return false;
	}
	return $long >= ip2long( '100.64.0.0' ) && $long <= ip2long( '100.127.255.255' );
}

function krv_tools_ip_is_public( string $ip ): bool {
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
		$norm = strtolower( $ip );
		if ( strpos( $norm, '::ffff:' ) === 0 ) {
			$v4 = substr( $ip, 7 );
			return krv_tools_ip_is_public( $v4 );
		}
	}
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		return false;
	}
	if ( krv_tools_is_cgnat( $ip ) ) {
		return false;
	}
	return true;
}

/**
 * Turn a typed host into an IP when it is an IP trick, or null for a name.
 */
function krv_tools_literal_ip( string $host ): ?string {
	$host = strtolower( trim( $host, '[]' ) );
	if ( $host === '' ) {
		return null;
	}
	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return $host;
	}
	if ( preg_match( '/^\d+$/', $host ) ) {
		$n = (float) $host;
		if ( $n < 0 || $n > 4294967295 ) {
			return '0.0.0.0';
		}
		return long2ip( (int) $n );
	}
	if ( preg_match( '/^0x[0-9a-f.]+$/i', $host ) || preg_match( '/(^|\.)0[0-7]/', $host ) ) {
		return '0.0.0.0';
	}
	return null;
}

/**
 * @param list<string> $own_ips
 * @return array{ok: bool, error: string, host: string, ips: list<string>, literal: bool}
 */
function krv_tools_assess_host( string $host, array $own_ips, ?callable $resolve = null ): array {
	$host = strtolower( trim( $host, " \t\n\r\0\x0B." ) );
	$fail = static function ( string $error ) use ( $host ): array {
		return array(
			'ok'      => false,
			'error'   => $error,
			'host'    => $host,
			'ips'     => array(),
			'literal' => false,
		);
	};

	if ( $host === '' || strlen( $host ) > 253 ) {
		return $fail( 'Не понял адрес.' );
	}
	if ( $host === 'localhost' || substr( $host, -6 ) === '.local' || substr( $host, -10 ) === '.localhost' ) {
		return $fail( 'Этот адрес проверять нельзя.' );
	}

	$literal = krv_tools_literal_ip( $host );
	if ( $literal !== null ) {
		if ( ! krv_tools_ip_is_public( $literal ) || in_array( $literal, $own_ips, true ) ) {
			return array(
				'ok'      => false,
				'error'   => 'Этот адрес проверять нельзя.',
				'host'    => $host,
				'ips'     => array(),
				'literal' => true,
			);
		}
		return array(
			'ok'      => true,
			'error'   => '',
			'host'    => $host,
			'ips'     => array( $literal ),
			'literal' => true,
		);
	}

	$ascii = $host;
	if ( preg_match( '/[^\x20-\x7e]/', $host ) ) {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			return $fail( 'Не понял адрес.' );
		}
		$converted = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		if ( ! is_string( $converted ) || $converted === '' ) {
			return $fail( 'Не понял адрес.' );
		}
		$ascii = strtolower( $converted );
	}
	if ( ! preg_match( '/^[a-z0-9.-]+$/', $ascii ) || strpos( $ascii, '..' ) !== false ) {
		return $fail( 'Не понял адрес.' );
	}

	if ( $resolve ) {
		$ips = $resolve( $ascii );
	} else {
		$ips = krv_tools_resolve_public( $ascii );
	}
	if ( ! is_array( $ips ) ) {
		return $fail( 'Этот адрес проверять нельзя.' );
	}
	if ( $ips === array() ) {
		return $fail( 'Домен никуда не указывает.' );
	}
	foreach ( $ips as $ip ) {
		if ( ! is_string( $ip ) || ! krv_tools_ip_is_public( $ip ) ) {
			return $fail( 'Этот адрес проверять нельзя.' );
		}
	}

	return array(
		'ok'      => true,
		'error'   => '',
		'host'    => $ascii,
		'ips'     => array_values( $ips ),
		'literal' => false,
	);
}

/**
 * @return list<string>
 */
function krv_tools_resolve_public( string $host ): array {
	$ips = array();
	if ( function_exists( 'dns_get_record' ) ) {
		$records = @dns_get_record( $host, DNS_A + DNS_AAAA );
		if ( is_array( $records ) ) {
			foreach ( $records as $row ) {
				if ( ! empty( $row['ip'] ) ) {
					$ips[] = (string) $row['ip'];
				}
				if ( ! empty( $row['ipv6'] ) ) {
					$ips[] = (string) $row['ipv6'];
				}
			}
		}
	}
	if ( $ips === array() ) {
		$v4 = @gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$ips = $v4;
		}
	}
	return array_values( array_unique( $ips ) );
}

/**
 * @param list<string> $own_ips
 * @return array{ok: bool, error: string, url: string, host: string, ips: list<string>}
 */
function krv_tools_assess_url( string $raw, array $own_ips, ?callable $resolve = null ): array {
	$raw = trim( $raw );
	if ( $raw === '' ) {
		return array( 'ok' => false, 'error' => 'Впишите домен.', 'url' => '', 'host' => '', 'ips' => array() );
	}
	if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
		$raw = 'https://' . $raw;
	}
	$parts = wp_parse_url_fallback( $raw );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return array( 'ok' => false, 'error' => 'Не понял адрес.', 'url' => '', 'host' => '', 'ips' => array() );
	}
	$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
	if ( $scheme !== 'http' && $scheme !== 'https' ) {
		return array( 'ok' => false, 'error' => 'Нужен адрес http или https.', 'url' => '', 'host' => '', 'ips' => array() );
	}
	if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
		return array( 'ok' => false, 'error' => 'Этот адрес проверять нельзя.', 'url' => '', 'host' => '', 'ips' => array() );
	}
	$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( $scheme === 'https' ? 443 : 80 );
	if ( $port !== 80 && $port !== 443 ) {
		return array( 'ok' => false, 'error' => 'Проверяю только порты 80 и 443.', 'url' => '', 'host' => '', 'ips' => array() );
	}

	$host = (string) $parts['host'];
	$assess = krv_tools_assess_host( $host, $own_ips, $resolve );
	if ( ! $assess['ok'] ) {
		return array(
			'ok'    => false,
			'error' => $assess['error'],
			'url'   => '',
			'host'  => $host,
			'ips'   => array(),
		);
	}

	$path = (string) ( $parts['path'] ?? '/' );
	if ( $path === '' ) {
		$path = '/';
	}
	$url = $scheme . '://' . $assess['host'] . $path;
	if ( ! empty( $parts['query'] ) ) {
		$url .= '?' . $parts['query'];
	}

	return array(
		'ok'    => true,
		'error' => '',
		'url'   => $url,
		'host'  => $assess['host'],
		'ips'   => $assess['ips'],
	);
}

/**
 * wp_parse_url when WordPress is loaded, parse_url otherwise.
 *
 * @return array<string, mixed>|false
 */
function wp_parse_url_fallback( string $url ) {
	if ( function_exists( 'wp_parse_url' ) ) {
		return wp_parse_url( $url );
	}
	$parts = parse_url( $url );
	return is_array( $parts ) ? $parts : false;
}
