<?php
/**
 * Move-check and passive WordPress vulnerability check.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array<string, mixed>
 */
function krv_tools_move_check( string $raw ): array {
	$own    = krv_tools_own_literal_ips();
	$assess = krv_tools_assess_url( $raw, $own );
	if ( ! $assess['ok'] ) {
		return array(
			'ok'    => false,
			'error' => $assess['error'],
			'items' => array(),
		);
	}

	$host  = $assess['host'];
	$items = array();
	$dns   = krv_tools_dns_items( $host );
	$items = array_merge( $items, $dns['items'] );

	if ( empty( $dns['addresses'] ) ) {
		$items[] = krv_tools_item( 'http', 'Сайт', 'red', 'Домен не открывается, дальше смотреть нечего.' );
		return array( 'ok' => true, 'error' => '', 'host' => $host, 'items' => $items );
	}

	$items[] = krv_tools_ssl_item( $host, $dns['addresses'] );
	$items   = array_merge( $items, krv_tools_http_items( $host, $own ) );
	$items[] = krv_tools_robots_item( $host, $dns['addresses'], $own );
	$items[] = krv_tools_checkhost_item( $host );

	return array(
		'ok'    => true,
		'error' => '',
		'host'  => $host,
		'items' => $items,
	);
}

/**
 * @return array{items: list<array<string, string>>, addresses: list<string>}
 */
function krv_tools_dns_items( string $host ): array {
	$items = array();
	$rows  = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A + DNS_AAAA + DNS_MX + DNS_NS + DNS_TXT ) : array();
	if ( ! is_array( $rows ) ) {
		$rows = array();
	}

	$a = array();
	$aaaa = array();
	$mx = array();
	$ns = array();
	$txt = array();
	$ttl = null;
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$type = (string) ( $row['type'] ?? '' );
		if ( isset( $row['ttl'] ) && ( $ttl === null || (int) $row['ttl'] < $ttl ) && ( $type === 'A' || $type === 'AAAA' ) ) {
			$ttl = (int) $row['ttl'];
		}
		if ( $type === 'A' && ! empty( $row['ip'] ) ) {
			$a[] = (string) $row['ip'];
		}
		if ( $type === 'AAAA' && ! empty( $row['ipv6'] ) ) {
			$aaaa[] = (string) $row['ipv6'];
		}
		if ( $type === 'MX' && ! empty( $row['target'] ) ) {
			$mx[] = (string) $row['target'];
		}
		if ( $type === 'NS' && ! empty( $row['target'] ) ) {
			$ns[] = (string) $row['target'];
		}
		if ( $type === 'TXT' && ! empty( $row['txt'] ) ) {
			$txt[] = (string) $row['txt'];
		}
	}

	$addresses = array_values( array_unique( array_merge( $a, $aaaa ) ) );
	if ( $a === array() && $aaaa === array() ) {
		$items[] = krv_tools_item( 'a', 'A и AAAA', 'red', 'Записей адреса нет. Сайт с этого домена не откроется.' );
	} else {
		$text = 'A: ' . ( $a === array() ? 'нет' : implode( ', ', $a ) );
		$text .= '. AAAA: ' . ( $aaaa === array() ? 'нет' : implode( ', ', $aaaa ) ) . '.';
		$items[] = krv_tools_item( 'a', 'A и AAAA', 'green', $text );
	}

	if ( $ttl === null ) {
		$items[] = krv_tools_item( 'ttl', 'TTL', 'yellow', 'TTL у адреса не увидел. Перед переездом всё равно опустите его до 300 секунд.' );
	} elseif ( $ttl > 300 ) {
		$items[] = krv_tools_item( 'ttl', 'TTL', 'yellow', 'Сейчас TTL ' . $ttl . ' секунд. За сутки до переезда поставьте 300, иначе часть людей ещё долго пойдёт на старый сервер.' );
	} else {
		$items[] = krv_tools_item( 'ttl', 'TTL', 'green', 'TTL ' . $ttl . ' секунд, для переезда уже короткий.' );
	}

	$items[] = $ns === array()
		? krv_tools_item( 'ns', 'NS', 'red', 'Серверы имён не нашлись. Без них домен не делегирован.' )
		: krv_tools_item( 'ns', 'NS', 'green', 'Серверы имён: ' . implode( ', ', $ns ) . '.' );

	$items[] = $mx === array()
		? krv_tools_item( 'mx', 'Почта MX', 'yellow', 'MX нет. Если почта на этом домене нужна, заведите записи до смены хостинга.' )
		: krv_tools_item( 'mx', 'Почта MX', 'green', 'Почта идёт на ' . implode( ', ', $mx ) . '.' );

	$spf = false;
	foreach ( $txt as $line ) {
		if ( stripos( $line, 'v=spf1' ) === 0 || stripos( $line, 'v=spf1' ) !== false ) {
			$spf = true;
		}
	}
	$items[] = $spf
		? krv_tools_item( 'spf', 'SPF', 'green', 'SPF в TXT есть. При переезде почты не потеряйте эту строку.' )
		: krv_tools_item( 'spf', 'SPF', 'yellow', 'SPF не нашёл. Чужие смогут слать письма от имени домена.' );

	$dmarc_rows = function_exists( 'dns_get_record' ) ? @dns_get_record( '_dmarc.' . $host, DNS_TXT ) : array();
	$dmarc      = false;
	if ( is_array( $dmarc_rows ) ) {
		foreach ( $dmarc_rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['txt'] ) && stripos( (string) $row['txt'], 'v=DMARC1' ) !== false ) {
				$dmarc = true;
			}
		}
	}
	$items[] = $dmarc
		? krv_tools_item( 'dmarc', 'DMARC', 'green', 'Запись _dmarc есть.' )
		: krv_tools_item( 'dmarc', 'DMARC', 'yellow', 'DMARC нет. Для почты это следующий шаг после SPF.' );

	return array( 'items' => $items, 'addresses' => $addresses );
}

/**
 * @param list<string> $ips
 * @return array<string, string>
 */
function krv_tools_ssl_item( string $host, array $ips ): array {
	$ip = '';
	foreach ( $ips as $candidate ) {
		if ( filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ip = $candidate;
			break;
		}
	}
	if ( $ip === '' ) {
		$ip = (string) ( $ips[0] ?? '' );
	}
	if ( $ip === '' ) {
		return krv_tools_item( 'ssl', 'Сертификат', 'red', 'Нет адреса, к которому можно подключиться по HTTPS.' );
	}

	$cert = krv_tools_read_cert( $ip, $host, true );
	$trusted = $cert !== null;
	if ( ! $trusted ) {
		$cert = krv_tools_read_cert( $ip, $host, false );
	}
	if ( ! is_array( $cert ) ) {
		return krv_tools_item( 'ssl', 'Сертификат', 'red', 'HTTPS не ответил или сертификат не прочитался.' );
	}

	$until = isset( $cert['validTo_time_t'] ) ? (int) $cert['validTo_time_t'] : 0;
	$days  = $until > 0 ? (int) floor( ( $until - time() ) / 86400 ) : -1;
	$names = array();
	if ( ! empty( $cert['subject']['CN'] ) ) {
		$names[] = (string) $cert['subject']['CN'];
	}
	if ( ! empty( $cert['extensions']['subjectAltName'] ) ) {
		foreach ( explode( ',', (string) $cert['extensions']['subjectAltName'] ) as $piece ) {
			$piece = trim( $piece );
			if ( stripos( $piece, 'DNS:' ) === 0 ) {
				$names[] = substr( $piece, 4 );
			}
		}
	}
	$match = krv_tools_name_matches( $host, $names );
	$issuer = (string) ( $cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? 'не написано' );

	if ( ! $trusted || $days < 0 || ! $match ) {
		$why = array();
		if ( ! $trusted ) {
			$why[] = 'браузер ему не доверяет';
		}
		if ( $days < 0 ) {
			$why[] = 'срок истёк';
		}
		if ( ! $match ) {
			$why[] = 'имя в сертификате другое';
		}
		return krv_tools_item( 'ssl', 'Сертификат', 'red', 'Проблема: ' . implode( ', ', $why ) . '. Выдал ' . $issuer . '.' );
	}
	if ( $days < 14 ) {
		return krv_tools_item( 'ssl', 'Сертификат', 'yellow', 'Имя совпадает, выдал ' . $issuer . '. До конца ' . $days . ' дн., продлите до переезда.' );
	}
	return krv_tools_item( 'ssl', 'Сертификат', 'green', 'Имя совпадает, выдал ' . $issuer . '. До конца ' . $days . ' дн.' );
}

/**
 * @return array<string, mixed>|null
 */
function krv_tools_read_cert( string $ip, string $host, bool $verify ) {
	$context = stream_context_create(
		array(
			'ssl' => array(
				'capture_peer_cert' => true,
				'verify_peer'       => $verify,
				'verify_peer_name'  => $verify,
				'peer_name'         => $host,
				'SNI_enabled'       => true,
				'allow_self_signed' => ! $verify,
			),
		)
	);
	$errno  = 0;
	$errstr = '';
	$fp     = @stream_socket_client( 'ssl://' . $ip . ':443', $errno, $errstr, 6, STREAM_CLIENT_CONNECT, $context );
	if ( ! is_resource( $fp ) ) {
		return null;
	}
	$params = stream_context_get_params( $fp );
	fclose( $fp );
	if ( empty( $params['options']['ssl']['peer_certificate'] ) ) {
		return null;
	}
	$parsed = openssl_x509_parse( $params['options']['ssl']['peer_certificate'] );
	return is_array( $parsed ) ? $parsed : null;
}

/**
 * @param list<string> $names
 */
function krv_tools_name_matches( string $host, array $names ): bool {
	$host = strtolower( $host );
	foreach ( $names as $name ) {
		$name = strtolower( trim( $name ) );
		if ( $name === $host ) {
			return true;
		}
		if ( strpos( $name, '*.' ) === 0 ) {
			$suffix = substr( $name, 1 );
			if ( substr( $host, -strlen( $suffix ) ) === $suffix && substr_count( substr( $host, 0, -strlen( $suffix ) ), '.' ) === 0 ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * @param list<string> $own
 * @return list<array<string, string>>
 */
function krv_tools_http_items( string $host, array $own ): array {
	$items   = array();
	$https   = krv_tools_fetch_chain( 'https://' . $host . '/', $own );
	$http    = krv_tools_fetch_chain( 'http://' . $host . '/', $own );
	$final   = $https['final'];
	$last    = $https['chain'] !== array() ? $https['chain'][ count( $https['chain'] ) - 1 ] : null;

	if ( ! empty( $https['blocked'] ) || ! empty( $http['blocked'] ) ) {
		$items[] = krv_tools_item( 'redirect', 'Редиректы', 'red', 'Цепочка уводит на адрес, который я не открываю. Проверку на этом остановил.' );
		return $items;
	}

	if ( ! is_array( $last ) || (int) $last['code'] === 0 ) {
		$items[] = krv_tools_item( 'home', 'Главная', 'red', 'HTTPS не ответил.' );
	} else {
		$code = (int) $last['code'];
		$tone = ( $code >= 200 && $code < 400 ) ? 'green' : 'red';
		$items[] = krv_tools_item( 'home', 'Главная', $tone, 'Код ' . $code . ', ответ за ' . (int) $last['time_ms'] . ' мс.' );
		$items[] = $last['http_version'] === 'HTTP/2' || $last['http_version'] === 'HTTP/3'
			? krv_tools_item( 'h2', 'HTTP/2', 'green', 'Сервер говорит ' . $last['http_version'] . '.' )
			: krv_tools_item( 'h2', 'HTTP/2', 'yellow', $last['http_version'] !== '' ? 'Сейчас ' . $last['http_version'] . '. HTTP/2 лучше включить до переезда, чтобы не ловить разницу.' : 'Версию протокола не увидел.' );
		$enc = strtolower( (string) $last['encoding'] );
		if ( $enc === '' ) {
			$probe_assess = krv_tools_assess_url( 'https://' . $host . '/', $own );
			if ( ! empty( $probe_assess['ok'] ) ) {
				$probe = krv_tools_http_request(
					$probe_assess['url'],
					$probe_assess['host'],
					$probe_assess['ips'],
					array( 'Accept-Encoding: gzip, deflate, br' ),
					6,
					2048
				);
				$enc = strtolower( (string) ( $probe['headers']['content-encoding'] ?? '' ) );
			}
		}
		$has_gzip = strpos( $enc, 'gzip' ) !== false;
		$has_br   = strpos( $enc, 'br' ) !== false;
		if ( $has_gzip || $has_br ) {
			$items[] = krv_tools_item( 'enc', 'Сжатие', 'green', 'Главная сжимается: ' . ( $enc !== '' ? $enc : 'да' ) . '.' );
		} else {
			$items[] = krv_tools_item( 'enc', 'Сжатие', 'yellow', 'Сжатия gzip или brotli в ответе нет. На новом хостинге включите его.' );
		}
	}

	$http_final = '';
	if ( $http['chain'] !== array() ) {
		$end = $http['chain'][ count( $http['chain'] ) - 1 ];
		$http_final = (string) $end['url'];
	}
	if ( $http_final !== '' && stripos( $http_final, 'https://' ) === 0 ) {
		$items[] = krv_tools_item( 'https', 'http на https', 'green', 'Открытый http уходит на ' . $http_final . '.' );
	} else {
		$items[] = krv_tools_item( 'https', 'http на https', 'red', 'http не доводит до https. После переезда люди и поисковик могут остаться на старой схеме.' );
	}

	$apex = preg_replace( '/^www\./', '', $host );
	$www_host = 'www.' . $apex;
	$other = $host === $www_host ? $apex : $www_host;
	$other_chain = krv_tools_fetch_chain( 'https://' . $other . '/', $own );
	if ( ! empty( $other_chain['blocked'] ) ) {
		$items[] = krv_tools_item( 'www', 'www и без www', 'red', 'Второй адрес уводит куда-то, куда я не хожу.' );
	} else {
		$a_url = is_array( $last ) ? (string) $last['url'] : '';
		$b_url = $other_chain['chain'] !== array() ? (string) $other_chain['chain'][ count( $other_chain['chain'] ) - 1 ]['url'] : '';
		$a_host = (string) wp_parse_url( $a_url, PHP_URL_HOST );
		$b_host = (string) wp_parse_url( $b_url, PHP_URL_HOST );
		if ( $a_host !== '' && $a_host === $b_host ) {
			$items[] = krv_tools_item( 'www', 'www и без www', 'green', 'Оба адреса сходятся на ' . $a_host . '.' );
		} elseif ( $b_url === '' ) {
			$items[] = krv_tools_item( 'www', 'www и без www', 'yellow', 'Второй адрес не ответил. Решите, какой вариант основной, и направьте второй на него.' );
		} else {
			$items[] = krv_tools_item( 'www', 'www и без www', 'yellow', 'Адреса расходятся: ' . $a_host . ' и ' . $b_host . '. Оставьте один.' );
		}
	}

	return $items;
}

/**
 * @param list<string> $ips
 * @param list<string> $own
 * @return array<string, string>
 */
function krv_tools_robots_item( string $host, array $ips, array $own ): array {
	$robots = krv_tools_http_request( 'https://' . $host . '/robots.txt', $host, $ips, array(), 6, 200000 );
	$has_robots = (int) $robots['code'] === 200 && strlen( $robots['body'] ) > 0;
	$sitemap_ok = false;
	$candidates = array( 'https://' . $host . '/sitemap.xml', 'https://' . $host . '/sitemap_index.xml' );
	if ( $has_robots && preg_match_all( '/sitemap:\s*(\S+)/i', $robots['body'], $found ) ) {
		foreach ( $found[1] as $url ) {
			$candidates[] = $url;
		}
	}
	foreach ( array_slice( array_unique( $candidates ), 0, 3 ) as $url ) {
		$check = krv_tools_assess_url( $url, $own );
		if ( ! $check['ok'] || $check['host'] !== $host ) {
			continue;
		}
		$resp = krv_tools_fetch_chain( $check['url'], $own );
		$last = $resp['chain'] !== array() ? $resp['chain'][ count( $resp['chain'] ) - 1 ] : null;
		if ( empty( $resp['blocked'] ) && is_array( $last ) && (int) $last['code'] === 200 ) {
			$sitemap_ok = true;
			break;
		}
	}
	if ( $has_robots && $sitemap_ok ) {
		return krv_tools_item( 'robots', 'robots и sitemap', 'green', 'robots.txt и карта сайта открываются.' );
	}
	if ( $has_robots || $sitemap_ok ) {
		return krv_tools_item( 'robots', 'robots и sitemap', 'yellow', $has_robots ? 'robots.txt есть, карту сайта не открыл.' : 'Карта сайта есть, robots.txt не открылся.' );
	}
	return krv_tools_item( 'robots', 'robots и sitemap', 'yellow', 'Ни robots.txt, ни sitemap.xml не открылись. После переезда поисковик будет идти вслепую.' );
}

/**
 * @return array<string, string>
 */
function krv_tools_checkhost_item( string $host ): array {
	if ( ! function_exists( 'wp_remote_get' ) ) {
		return krv_tools_item( 'geo', 'Из других сетей', 'yellow', 'Проверку check-host пропустил.' );
	}
	$url = 'https://check-host.net/check-http?host=' . rawurlencode( 'https://' . $host ) . '&max_nodes=3';
	$browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 8,
			'redirection' => 1,
			'user-agent'  => $browser,
			'headers'     => array( 'Accept' => 'application/json' ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return krv_tools_item( 'geo', 'Из других сетей', 'yellow', 'check-host не ответил, этот пункт пропускаю. Остальные проверки свои.' );
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$id   = is_array( $data ) ? (string) ( $data['request_id'] ?? '' ) : '';
	if ( $id === '' || ! preg_match( '/^[a-z0-9]+$/i', $id ) ) {
		return krv_tools_item( 'geo', 'Из других сетей', 'yellow', 'check-host не дал номер заявки. Пункт пропускаю.' );
	}
	usleep( 2500000 );
	$poll = wp_remote_get(
		'https://check-host.net/check-result/' . rawurlencode( $id ),
		array(
			'timeout'    => 8,
			'user-agent' => $browser,
			'headers'    => array( 'Accept' => 'application/json' ),
		)
	);
	if ( is_wp_error( $poll ) ) {
		return krv_tools_item( 'geo', 'Из других сетей', 'yellow', 'Не дождались ответа check-host.' );
	}
	$result = json_decode( (string) wp_remote_retrieve_body( $poll ), true );
	$ready  = 0;
	$ok     = 0;
	if ( is_array( $result ) ) {
		foreach ( $result as $node ) {
			if ( ! is_array( $node ) || ! isset( $node[0] ) || ! is_array( $node[0] ) ) {
				continue;
			}
			$ready++;
			$row  = $node[0];
			$flag = isset( $row[0] ) ? (int) $row[0] : 0;
			$code = isset( $row[3] ) ? (int) $row[3] : 0;
			if ( $flag === 1 && $code >= 200 && $code < 400 ) {
				$ok++;
			}
		}
	}
	if ( $ready === 0 ) {
		return krv_tools_item( 'geo', 'Из других сетей', 'yellow', 'Не дождались ответа check-host.' );
	}
	$tone = $ok === $ready ? 'green' : ( $ok > 0 ? 'yellow' : 'red' );
	return krv_tools_item( 'geo', 'Из других сетей', $tone, 'Ответили ' . $ok . ' из ' . $ready . ' точек check-host.' );
}

/**
 * @return array<string, mixed>
 */
function krv_tools_wpvuln_check( string $raw ): array {
	$own    = krv_tools_own_literal_ips();
	$assess = krv_tools_assess_url( $raw, $own );
	if ( ! $assess['ok'] ) {
		return array( 'ok' => false, 'error' => $assess['error'], 'items' => array() );
	}

	$chain = krv_tools_fetch_chain( $assess['url'], $own );
	if ( ! empty( $chain['blocked'] ) ) {
		return array(
			'ok'    => false,
			'error' => 'Сайт перенаправляет на адрес, который я не открываю.',
			'items' => array(),
		);
	}
	$final = $chain['final'];
	if ( ! is_array( $final ) || (int) $final['code'] === 0 ) {
		return array(
			'ok'    => true,
			'error' => '',
			'host'  => $assess['host'],
			'items' => array( krv_tools_item( 'down', 'Сайт', 'red', 'Адрес не ответил. Проверять нечего.' ) ),
			'findings' => array(),
		);
	}
	if ( (int) $final['code'] >= 400 ) {
		return array(
			'ok'    => true,
			'error' => '',
			'host'  => $assess['host'],
			'items' => array( krv_tools_item( 'down', 'Сайт', 'red', 'Главная ответила кодом ' . (int) $final['code'] . '.' ) ),
			'findings' => array(),
		);
	}

	$html    = (string) $final['body'];
	$signals = krv_tools_wp_signals( $html );
	if ( ! $signals['is_wp'] ) {
		return array(
			'ok'    => true,
			'error' => '',
			'host'  => $assess['host'],
			'items' => array( krv_tools_item( 'nowp', 'WordPress', 'yellow', 'Похоже, это не WordPress, или следы закрыты. Версию и плагины снаружи не видно.' ) ),
			'findings' => array(),
		);
	}

	$items = array();
	if ( $signals['version'] === '' ) {
		$items[] = krv_tools_item( 'core', 'Версия', 'yellow', 'Следы WordPress есть, номер версии спрятан.' );
	} elseif ( strpos( $signals['version'], '.' ) === false ) {
		$items[] = krv_tools_item( 'core', 'Версия', 'yellow', 'В адресах файлов видна только основная версия ' . $signals['version'] . ', точный номер спрятан.' );
	} else {
		$items[] = krv_tools_item( 'core', 'Версия', 'green', 'На странице видна версия ' . $signals['version'] . '.' );
	}

	$final_host = (string) wp_parse_url( (string) ( $chain['chain'][ count( $chain['chain'] ) - 1 ]['url'] ?? $assess['url'] ), PHP_URL_HOST );
	if ( $final_host === '' ) {
		$final_host = $assess['host'];
	}
	$pin_assess = krv_tools_assess_host( $final_host, $own );
	$ips        = $pin_assess['ok'] ? $pin_assess['ips'] : $assess['ips'];

	$plugins = array();
	foreach ( array_slice( $signals['plugins'], 0, 8 ) as $slug ) {
		$version = krv_tools_readme_version( $final_host, $ips, $own, 'plugins', $slug );
		$plugins[] = array( 'slug' => $slug, 'version' => $version );
	}
	$themes = array();
	foreach ( array_slice( $signals['themes'], 0, 2 ) as $slug ) {
		$version = krv_tools_readme_version( $final_host, $ips, $own, 'themes', $slug );
		$themes[] = array( 'slug' => $slug, 'version' => $version );
	}

	$findings = array();
	if ( $signals['version'] !== '' ) {
		$findings = array_merge( $findings, krv_tools_wpvuln_match( 'core', 'ядро', $signals['version'], krv_tools_wpvuln_api( 'core/' . rawurlencode( $signals['version'] ) ) ) );
	}
	foreach ( $plugins as $plugin ) {
		$api = krv_tools_wpvuln_api( 'plugin/' . rawurlencode( $plugin['slug'] ) );
		$findings = array_merge( $findings, krv_tools_wpvuln_match( 'plugin', $plugin['slug'], $plugin['version'], $api ) );
	}
	foreach ( $themes as $theme ) {
		$api = krv_tools_wpvuln_api( 'theme/' . rawurlencode( $theme['slug'] ) );
		$findings = array_merge( $findings, krv_tools_wpvuln_match( 'theme', $theme['slug'], $theme['version'], $api ) );
	}

	$seen = array();
	if ( $plugins !== array() ) {
		$names = array();
		foreach ( $plugins as $plugin ) {
			$names[] = $plugin['slug'] . ( $plugin['version'] !== '' ? ' ' . $plugin['version'] : '' );
		}
		$seen[] = 'Плагины в коде страницы: ' . implode( ', ', $names ) . '.';
	} else {
		$seen[] = 'Плагинов в открытом HTML нет. Скрытый плагин так не находится.';
	}
	if ( $themes !== array() ) {
		$names = array();
		foreach ( $themes as $theme ) {
			$names[] = $theme['slug'] . ( $theme['version'] !== '' ? ' ' . $theme['version'] : '' );
		}
		$seen[] = 'Тема: ' . implode( ', ', $names ) . '.';
	}
	$items[] = krv_tools_item( 'seen', 'Что видно', 'green', implode( ' ', $seen ) );

	$confirmed = 0;
	foreach ( $findings as $finding ) {
		if ( ! empty( $finding['applies'] ) ) {
			$confirmed++;
		}
	}
	$items[] = $confirmed > 0
		? krv_tools_item( 'cve', 'Известные дыры', 'red', 'По видимым версиям нашлось записей: ' . $confirmed . '. Ниже только то, что вернула база.' )
		: krv_tools_item( 'cve', 'Известные дыры', 'green', 'По тем версиям, которые удалось прочитать, база не нашла подходящих записей. Это не значит, что дыр нет.' );

	return array(
		'ok'       => true,
		'error'    => '',
		'host'     => $assess['host'],
		'items'    => $items,
		'findings' => $findings,
	);
}

/**
 * @return array{is_wp: bool, version: string, plugins: list<string>, themes: list<string>}
 */
function krv_tools_wp_signals( string $html ): array {
	$version = '';
	if ( preg_match( '/name=["\']generator["\'][^>]*content=["\']WordPress\s+([0-9][0-9.]*)/i', $html, $m ) || preg_match( '/content=["\']WordPress\s+([0-9][0-9.]*)["\'][^>]*name=["\']generator["\']/i', $html, $m ) ) {
		$version = $m[1];
	}
	if ( $version === '' && preg_match( '/wp-includes\/[^"\']+\?ver=([0-9][0-9.]*)/i', $html, $m ) ) {
		$version = $m[1];
	}
	$plugins = array();
	if ( preg_match_all( '#/wp-content/plugins/([a-z0-9][a-z0-9_-]{0,80})/#i', $html, $found ) ) {
		$plugins = array_values( array_unique( array_map( 'strtolower', $found[1] ) ) );
	}
	$themes = array();
	if ( preg_match_all( '#/wp-content/themes/([a-z0-9][a-z0-9_-]{0,80})/#i', $html, $found ) ) {
		$themes = array_values( array_unique( array_map( 'strtolower', $found[1] ) ) );
	}
	$is_wp = $version !== '' || $plugins !== array() || $themes !== array() || stripos( $html, 'wp-content/' ) !== false || stripos( $html, 'wp-includes/' ) !== false;
	return array(
		'is_wp'   => $is_wp,
		'version' => $version,
		'plugins' => $plugins,
		'themes'  => $themes,
	);
}

/**
 * @param list<string> $ips
 * @param list<string> $own
 */
function krv_tools_readme_version( string $host, array $ips, array $own, string $kind, string $slug ): string {
	if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,80}$/', $slug ) ) {
		return '';
	}
	if ( $kind !== 'plugins' && $kind !== 'themes' ) {
		return '';
	}
	$url = 'https://' . $host . '/wp-content/' . $kind . '/' . $slug . '/readme.txt';
	$check = krv_tools_assess_url( $url, $own );
	if ( ! $check['ok'] || $check['host'] !== $host ) {
		return '';
	}
	$response = krv_tools_http_request( $check['url'], $host, $ips, array(), 6, 200000 );
	if ( (int) $response['code'] !== 200 ) {
		return '';
	}
	if ( preg_match( '/^stable tag:\s*([0-9][0-9a-zA-Z._-]*)/mi', $response['body'], $m ) ) {
		return $m[1];
	}
	return '';
}

/**
 * @return array<string, mixed>
 */
function krv_tools_wpvuln_api( string $path ): array {
	$path = ltrim( $path, '/' );
	$key  = 'krv_wpvuln_' . md5( $path );
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$response = wp_remote_get(
		'https://www.wpvulnerability.net/' . $path,
		array(
			'timeout' => 8,
			'headers' => array( 'Accept' => 'application/json' ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array( 'error' => 1 );
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) ) {
		return array( 'error' => 1 );
	}
	set_transient( $key, $data, 12 * HOUR_IN_SECONDS );
	return $data;
}

/**
 * @param array<string, mixed> $payload
 * @return list<array<string, mixed>>
 */
function krv_tools_wpvuln_match( string $kind, string $label, string $version, array $payload ): array {
	$rows = $payload['data']['vulnerability'] ?? null;
	if ( ! is_array( $rows ) ) {
		return array();
	}
	$out = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$applies = $version === '' ? false : krv_tools_version_applies( $version, $row['operator'] ?? array() );
		if ( $version !== '' && ! $applies ) {
			continue;
		}
		$cves = array();
		if ( ! empty( $row['source'] ) && is_array( $row['source'] ) ) {
			foreach ( $row['source'] as $source ) {
				if ( ! is_array( $source ) ) {
					continue;
				}
				$id = (string) ( $source['id'] ?? '' );
				if ( $id === '' ) {
					continue;
				}
				$cves[] = array(
					'id'   => $id,
					'link' => (string) ( $source['link'] ?? '' ),
				);
			}
		}
		$op = is_array( $row['operator'] ?? null ) ? $row['operator'] : array();
		$fixed = '';
		if ( ! empty( $op['max_version'] ) && ( $op['max_operator'] ?? '' ) === 'lt' ) {
			$fixed = (string) $op['max_version'];
		}
		$severity = '';
		$raw_sev  = strtolower( (string) ( $row['impact']['cvss']['severity'] ?? '' ) );
		$map      = array(
			'c' => 'критично',
			'h' => 'высокая',
			'm' => 'средняя',
			'l' => 'низкая',
			'critical' => 'критично',
			'high' => 'высокая',
			'medium' => 'средняя',
			'low' => 'низкая',
		);
		if ( isset( $map[ $raw_sev ] ) ) {
			$severity = $map[ $raw_sev ];
		}
		$out[] = array(
			'kind'     => $kind,
			'label'    => $label,
			'version'  => $version,
			'applies'  => $applies,
			'cves'     => array_slice( $cves, 0, 4 ),
			'fixed'    => $fixed,
			'severity' => $severity,
			'name'     => (string) ( $row['name'] ?? '' ),
		);
		if ( count( $out ) >= 8 ) {
			break;
		}
	}
	return $out;
}

/**
 * @param mixed $operator
 */
function krv_tools_version_applies( string $version, $operator ): bool {
	if ( ! is_array( $operator ) ) {
		return true;
	}
	$min = $operator['min_version'] ?? null;
	$max = $operator['max_version'] ?? null;
	if ( $min ) {
		if ( ! krv_tools_version_cmp( $version, (string) ( $operator['min_operator'] ?? 'ge' ), (string) $min ) ) {
			return false;
		}
	}
	if ( $max ) {
		if ( ! krv_tools_version_cmp( $version, (string) ( $operator['max_operator'] ?? 'le' ), (string) $max ) ) {
			return false;
		}
	}
	return true;
}

function krv_tools_version_cmp( string $left, string $op, string $right ): bool {
	$cmp = version_compare( $left, $right );
	if ( $op === 'lt' ) {
		return $cmp < 0;
	}
	if ( $op === 'le' ) {
		return $cmp <= 0;
	}
	if ( $op === 'gt' ) {
		return $cmp > 0;
	}
	if ( $op === 'ge' ) {
		return $cmp >= 0;
	}
	if ( $op === 'eq' || $op === '=' ) {
		return $cmp === 0;
	}
	return false;
}

/**
 * @return array{id: string, title: string, status: string, text: string}
 */
function krv_tools_item( string $id, string $title, string $status, string $text ): array {
	if ( ! in_array( $status, array( 'green', 'yellow', 'red' ), true ) ) {
		$status = 'yellow';
	}
	return array(
		'id'     => $id,
		'title'  => $title,
		'status' => $status,
		'text'   => $text,
	);
}
