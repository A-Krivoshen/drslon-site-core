<?php
/**
 * Daily tariff refresh. A number changes only when the official page
 * still contains an unambiguous figure. Otherwise the old value stays.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function krv_rko_bundle(): array {
	$stored = get_option( 'krv_rko_tariffs' );
	if ( ! is_array( $stored ) || empty( $stored['tariffs'] ) || ! is_array( $stored['tariffs'] ) ) {
		$stored = krv_rko_default_bundle();
		update_option( 'krv_rko_tariffs', $stored, false );
	}
	return $stored;
}

function krv_rko_save_bundle( array $bundle ): void {
	update_option( 'krv_rko_tariffs', $bundle, false );
}

/**
 * @return array<string, string>
 */
function krv_rko_link_modes(): array {
	$modes = array();
	foreach ( krv_rko_default_links() as $row ) {
		$modes[ $row['bank'] ] = $row['mode'];
	}
	return $modes;
}

function krv_rko_link_label_ok( string $label ): bool {
	if ( $label === '' || strlen( $label ) > 80 ) {
		return false;
	}
	if ( preg_match( '/реферальн|партн/ui', $label ) ) {
		return false;
	}
	return true;
}

function krv_rko_link_url_ok( string $url ): bool {
	if ( stripos( $url, 'https://' ) !== 0 || strlen( $url ) > 300 ) {
		return false;
	}
	if ( preg_match( '/sber-ip|tbank-ip/i', $url ) ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return false;
	}
	if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
		return false;
	}
	$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
	return $scheme === 'https';
}

/**
 * Keep a known bank even when a stored row is unusable.
 *
 * @param array<int, mixed> $rows
 * @return list<array{bank: string, label: string, url: string, mode: string}>
 */
function krv_rko_sanitize_links( array $rows ): array {
	$modes = krv_rko_link_modes();
	$by_bank = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$bank  = isset( $row['bank'] ) ? trim( (string) $row['bank'] ) : '';
		$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
		$url   = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
		if ( ! isset( $modes[ $bank ] ) ) {
			continue;
		}
		if ( ! krv_rko_link_label_ok( $label ) || ! krv_rko_link_url_ok( $url ) ) {
			continue;
		}
		$by_bank[ $bank ] = array(
			'bank'  => $bank,
			'label' => $label,
			'url'   => $url,
			'mode'  => $modes[ $bank ],
		);
	}
	$clean = array();
	foreach ( krv_rko_default_links() as $fallback ) {
		$bank    = $fallback['bank'];
		$clean[] = isset( $by_bank[ $bank ] ) ? $by_bank[ $bank ] : $fallback;
	}
	return $clean;
}

/**
 * @return list<array{bank: string, label: string, url: string, mode: string}>
 */
function krv_rko_links(): array {
	$stored = get_option( 'krv_rko_bank_links' );
	if ( ! is_array( $stored ) || $stored === array() ) {
		$stored = krv_rko_default_links();
		update_option( 'krv_rko_bank_links', $stored, false );
	}
	return krv_rko_sanitize_links( $stored );
}

/**
 * @param array<int, mixed> $rows
 */
function krv_rko_save_links( array $rows ): void {
	update_option( 'krv_rko_bank_links', krv_rko_sanitize_links( $rows ), false );
}

function krv_rko_log_line( string $level, string $message ): void {
	$log = get_option( 'krv_rko_log', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$log[] = array(
		'ts'      => gmdate( 'c' ),
		'level'   => $level,
		'message' => $message,
	);
	update_option( 'krv_rko_log', array_slice( $log, -40 ), false );
}

/**
 * @param array<string, mixed> $opts bodies: map of url => text, used by the broken-page test
 * @return array{changed: list<string>, failed: list<string>, mailed: bool}
 */
function krv_rko_run_refresh( array $opts = array() ): array {
	$bundle  = krv_rko_bundle();
	$by_id   = array();
	foreach ( $bundle['tariffs'] as $index => $tariff ) {
		if ( is_array( $tariff ) && ! empty( $tariff['id'] ) ) {
			$by_id[ (string) $tariff['id'] ] = $index;
		}
	}

	$changed = array();
	$failed  = array();
	$today   = gmdate( 'Y-m-d' );
	$bodies  = isset( $opts['bodies'] ) && is_array( $opts['bodies'] ) ? $opts['bodies'] : array();

	$jobs = array(
		'sber-prime-min' => static function ( array $tariff ) use ( $bodies ): array {
			$html = krv_rko_load_source( 'https://www.sberbank.ru/ru/s_m_business/sbo', $bodies );
			$pdf  = krv_rko_load_source( 'https://www.sberbank.ru/common/img/uploaded/mmb/tariffs/business_prime_s_01102026.pdf', $bodies );
			if ( ! $html['ok'] || ! $pdf['ok'] ) {
				return krv_rko_fail( 'страница или PDF Сбера не открылись' );
			}
			$text = $html['text'];
			$pdf_text = $pdf['text'];
			if ( ! preg_match( '/другие\s+банки/u', $text ) || ! preg_match( '/плат[её]ж/u', $text ) ) {
				return krv_rko_fail( 'на странице Сбера не нашёл плату за платёж в другой банк' );
			}
			if ( ! preg_match( '/менее/u', $pdf_text ) || ! preg_match( '/50\s*000/u', $pdf_text ) ) {
				return krv_rko_fail( 'в PDF Сбера не нашёл порог 50 000' );
			}
			$patch = array();
			if ( preg_match( '/в\s+другие\s+банки[^0-9]{0,80}(\d{2,4})\s*₽/u', $text, $m ) ) {
				$fee = (int) $m[1];
				if ( $fee >= 10 && $fee <= 500 ) {
					$patch['payments.each'] = $fee;
				}
			}
			if ( preg_match( '/(\d{2,4})\s*₽[\s\S]{0,400}менее\s+50\s*000/u', $pdf_text, $m ) ) {
				$fee = (int) $m[1];
				if ( $fee >= 100 && $fee <= 2000 ) {
					$patch['monthly.below'] = $fee;
				}
			}
			if ( ! isset( $patch['payments.each'] ) || ! isset( $patch['monthly.below'] ) ) {
				return krv_rko_fail( 'цифру Сбера нельзя прочитать однозначно' );
			}
			return array( 'ok' => true, 'patch' => $patch );
		},
		'tbank-simple' => static function () use ( $bodies ): array {
			return krv_rko_tbank_seen( $bodies );
		},
		'tbank-advanced' => static function () use ( $bodies ): array {
			return krv_rko_tbank_seen( $bodies );
		},
		'tbank-pro' => static function () use ( $bodies ): array {
			return krv_rko_tbank_seen( $bodies );
		},
		'tochka-start' => static function () use ( $bodies ): array {
			return krv_rko_tochka_price( $bodies, 'Начало', 'currentValue', 'monthly.rub' );
		},
		'tochka-growth' => static function () use ( $bodies ): array {
			return krv_rko_tochka_price( $bodies, 'Развитие', 'oldValue', 'monthly.rub' );
		},
		'tochka-all' => static function () use ( $bodies ): array {
			return krv_rko_tochka_price( $bodies, 'Можно всё', 'oldValue', 'monthly.rub' );
		},
		'vtb-percent' => static function () use ( $bodies ): array {
			return krv_rko_vtb_seen( $bodies );
		},
		'alfa-percent' => static function () use ( $bodies ): array {
			return krv_rko_alfa_seen( $bodies );
		},
		'alfa-under-1m' => static function () use ( $bodies ): array {
			return krv_rko_alfa_seen( $bodies );
		},
		'alfa-fast' => static function () use ( $bodies ): array {
			return krv_rko_alfa_seen( $bodies );
		},
		'alfa-active' => static function () use ( $bodies ): array {
			return krv_rko_alfa_seen( $bodies );
		},
	);

	foreach ( $jobs as $id => $job ) {
		if ( ! isset( $by_id[ $id ] ) ) {
			continue;
		}
		$index  = $by_id[ $id ];
		$tariff = $bundle['tariffs'][ $index ];
		$result = $job( $tariff );
		$was    = ! empty( $tariff['needs_review'] );
		if ( empty( $result['ok'] ) ) {
			$reason = (string) ( $result['reason'] ?? 'не разобрал страницу' );
			$bundle['tariffs'][ $index ]['needs_review']  = true;
			$bundle['tariffs'][ $index ]['review_reason'] = $reason;
			krv_rko_log_line( 'error', $tariff['bank'] . ' / ' . $tariff['name'] . ': ' . $reason . '. Старые цифры оставил.' );
			if ( ! $was || ! empty( $opts['force_mail'] ) ) {
				$failed[] = $tariff['bank'] . ' / ' . $tariff['name'] . ': ' . $reason;
			}
			continue;
		}
		$patch = is_array( $result['patch'] ?? null ) ? $result['patch'] : array();
		foreach ( $patch as $path => $value ) {
			$old = krv_rko_get_path( $bundle['tariffs'][ $index ], (string) $path );
			if ( (string) $old !== (string) $value ) {
				krv_rko_set_path( $bundle['tariffs'][ $index ], (string) $path, $value );
				$changed[] = $tariff['bank'] . ' / ' . $tariff['name'] . ': ' . $path . ' ' . $old . ' -> ' . $value;
				krv_rko_log_line( 'change', $tariff['bank'] . ' / ' . $tariff['name'] . ': ' . $path . ' было ' . $old . ', стало ' . $value );
			}
		}
		$bundle['tariffs'][ $index ]['checked']       = $today;
		$bundle['tariffs'][ $index ]['needs_review']  = false;
		$bundle['tariffs'][ $index ]['review_reason'] = '';
	}

	$bundle['checked'] = $today;
	krv_rko_save_bundle( $bundle );

	$mailed = false;
	if ( $changed !== array() || $failed !== array() || ! empty( $opts['force_mail'] ) ) {
		$lines = array( 'Проверка тарифов РКО.' );
		if ( $changed !== array() ) {
			$lines[] = 'Изменилось:';
			$lines   = array_merge( $lines, $changed );
		}
		if ( $failed !== array() ) {
			$lines[] = 'Не разобрал, старые цифры на месте:';
			$lines   = array_merge( $lines, $failed );
		}
		if ( $changed === array() && $failed === array() ) {
			$lines[] = 'Контрольный прогон пустой страницы: цифры не менял.';
		}
		$mailed = wp_mail( 'aleksey@krivoshein.site', 'Тарифы РКО: проверка', implode( "\n", $lines ) );
		krv_rko_log_line( $mailed ? 'mail' : 'error', $mailed ? 'Письмо ушло на почту.' : 'Письмо отправить не удалось.' );
	}

	return array(
		'changed' => $changed,
		'failed'  => $failed,
		'mailed'  => (bool) $mailed,
	);
}

/**
 * @param array<string, string> $bodies
 * @return array{ok: bool, text: string}
 */
function krv_rko_load_source( string $url, array $bodies ): array {
	if ( array_key_exists( $url, $bodies ) ) {
		$text = (string) $bodies[ $url ];
		return array( 'ok' => true, 'text' => $text, 'raw' => $text );
	}
	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 20,
			'redirection' => 3,
			'user-agent'  => 'Mozilla/5.0 (compatible; krivoshein-rko/1.0; +https://krivoshein.site/)',
		)
	);
	$body = '';
	$code = 0;
	if ( ! is_wp_error( $response ) ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
	}
	if ( preg_match( '/\.pdf(\?|$)/i', $url ) && strncmp( $body, '%PDF', 4 ) !== 0 ) {
		$pdf_body = krv_rko_curl_bytes( $url );
		if ( strncmp( $pdf_body, '%PDF', 4 ) === 0 ) {
			$body = $pdf_body;
			$code = 200;
		}
	}
	if ( $code < 200 || $code >= 300 || $body === '' ) {
		return array( 'ok' => false, 'text' => '', 'raw' => '' );
	}
	if ( strncmp( $body, '%PDF', 4 ) === 0 ) {
		$text = krv_rko_pdf_to_text( $body );
		return array( 'ok' => $text !== '', 'text' => $text, 'raw' => '' );
	}
	$decoded = html_entity_decode( $body, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$decoded = str_replace( "\xc2\xa0", ' ', $decoded );
	$text    = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $decoded ) ) );
	return array( 'ok' => $text !== '', 'text' => $text, 'raw' => $body );
}

function krv_rko_curl_bytes( string $url ): string {
	if ( ! function_exists( 'curl_init' ) || ! preg_match( '#^https://#i', $url ) ) {
		return '';
	}
	$ch = curl_init( $url );
	if ( $ch === false ) {
		return '';
	}
	$opts = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 25,
		CURLOPT_CONNECTTIMEOUT => 8,
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; krivoshein-rko/1.0; +https://krivoshein.site/)',
		CURLOPT_HTTPHEADER     => array( 'Accept-Encoding: identity' ),
	);
	if ( defined( 'CURLOPT_HTTP_CONTENT_DECODING' ) ) {
		$opts[ CURLOPT_HTTP_CONTENT_DECODING ] = 0;
	}
	if ( defined( 'CURLPROTO_HTTPS' ) ) {
		$opts[ CURLOPT_PROTOCOLS ] = CURLPROTO_HTTPS;
	}
	curl_setopt_array( $ch, $opts );
	$body = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );
	if ( ! is_string( $body ) || $code < 200 || $code >= 300 ) {
		return '';
	}
	return $body;
}

function krv_rko_pdf_to_text( string $bytes ): string {
	if ( ! function_exists( 'proc_open' ) ) {
		return '';
	}
	$bin = '';
	foreach ( array( '/usr/bin/pdftotext', '/usr/local/bin/pdftotext' ) as $path ) {
		if ( is_executable( $path ) ) {
			$bin = $path;
			break;
		}
	}
	if ( $bin === '' ) {
		return '';
	}
	$dir = wp_tempnam( 'rko-pdf' );
	if ( ! is_string( $dir ) || $dir === '' ) {
		return '';
	}
	@unlink( $dir );
	$pdf = $dir . '.pdf';
	$txt = $dir . '.txt';
	file_put_contents( $pdf, $bytes );
	$proc = proc_open( array( $bin, '-q', $pdf, $txt ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $proc ) ) {
		@unlink( $pdf );
		return '';
	}
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $proc );
	$text = is_readable( $txt ) ? (string) file_get_contents( $txt ) : '';
	@unlink( $pdf );
	@unlink( $txt );
	return $text;
}

/**
 * @param array<string, string> $bodies
 * @return array{ok: bool, patch?: array<string, int>, reason?: string}
 */
function krv_rko_tochka_price( array $bodies, string $title, string $field, string $path ): array {
	$page = krv_rko_load_source( 'https://tochka.com/tariffs/ip/', $bodies );
	if ( ! $page['ok'] ) {
		return krv_rko_fail( 'страница Точки не открылась' );
	}
	$hay = str_replace( '\\"', '"', (string) ( $page['raw'] ?? '' ) );
	if ( $hay === '' ) {
		$hay = (string) $page['text'];
	}
	if ( $field === 'oldValue' ) {
		$pattern = '/"title":"' . preg_quote( $title, '/' ) . '".{0,600}?"price":\{"currentValue":\d+,"oldValue":(\d+)/u';
	} else {
		$pattern = '/"title":"' . preg_quote( $title, '/' ) . '".{0,600}?"price":\{"currentValue":(\d+)/u';
	}
	if ( ! preg_match( $pattern, $hay, $m ) ) {
		return krv_rko_fail( 'на странице Точки не нашёл цену тарифа ' . $title );
	}
	$value = (int) $m[1];
	if ( $value < 0 || $value > 50000 ) {
		return krv_rko_fail( 'цена Точки выглядит неправдоподобно' );
	}
	return array( 'ok' => true, 'patch' => array( $path => $value ) );
}

/**
 * @return array{ok: false, reason: string}
 */
/**
 * The tariff text is in the HTML, but an unclosed script makes strip_tags drop it.
 *
 * @param array<string, string> $bodies
 * @return array{ok: bool, patch?: array<string, int>, reason?: string}
 */
function krv_rko_vtb_seen( array $bodies ): array {
	$page = krv_rko_load_source( 'https://www.vtb.ru/malyj-biznes/otkryt-schet/pakety-uslug/prostoy-procent/', $bodies );
	if ( ! $page['ok'] ) {
		return krv_rko_fail( 'страница ВТБ не открылась' );
	}
	$hay = (string) ( $page['raw'] ?? '' );
	if ( $hay === '' ) {
		$hay = (string) $page['text'];
	}
	$hay = str_replace( "\xc2\xa0", ' ', html_entity_decode( $hay, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( ! preg_match( '/1%\s*от входящего оборота до 1/u', $hay ) || ! preg_match( '/2%\s*от входящего оборота/u', $hay ) ) {
		return krv_rko_fail( 'на странице ВТБ не нашёл шкалу 1% и 2%' );
	}
	return array( 'ok' => true, 'patch' => array() );
}

/**
 * @param array<string, string> $bodies
 * @return array{ok: bool, patch?: array<string, int>, reason?: string}
 */
function krv_rko_alfa_seen( array $bodies ): array {
	static $cached = null;
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$page = krv_rko_load_source( 'https://alfabank.ru/sme/raschetnyj-schet/tariffs', $bodies );
	if ( ! $page['ok'] ) {
		$cached = krv_rko_fail( 'страница Альфы не открылась' );
		return $cached;
	}
	$text = (string) ( $page['raw'] ?? '' ) . "\n" . (string) $page['text'];
	if ( strlen( $text ) < 500 || stripos( $text, 'servicepipe' ) !== false || ! preg_match( '/1990|1\s*990/u', $text ) ) {
		$cached = krv_rko_fail( 'страница Альфы открылась без таблицы тарифов' );
		return $cached;
	}
	$cached = array( 'ok' => true, 'patch' => array() );
	return $cached;
}

function krv_rko_fail( string $reason ): array {
	return array( 'ok' => false, 'reason' => $reason );
}

/**
 * Compare the fee fields of one tariff. Flags and the check date do not count.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 */
function krv_rko_tariff_fees_same( array $before, array $after, string $id ): bool {
	$pick = static function ( array $bundle ) use ( $id ): ?array {
		$tariffs = isset( $bundle['tariffs'] ) && is_array( $bundle['tariffs'] ) ? $bundle['tariffs'] : array();
		foreach ( $tariffs as $tariff ) {
			if ( ! is_array( $tariff ) || ( $tariff['id'] ?? '' ) !== $id ) {
				continue;
			}
			return array(
				'monthly'  => $tariff['monthly'] ?? null,
				'payments' => $tariff['payments'] ?? null,
				'self'     => $tariff['self'] ?? null,
				'cash'     => $tariff['cash'] ?? null,
				'side'     => $tariff['side'] ?? null,
				'pool'     => $tariff['pool'] ?? '',
			);
		}
		return null;
	};

	return wp_json_encode( $pick( $before ) ) === wp_json_encode( $pick( $after ) );
}

/**
 * Confirm the T-Bank PDF still shows the three standing monthly prices.
 * The column layout is too easy to misread, so this job does not rewrite numbers.
 *
 * @param array<string, string> $bodies
 * @return array{ok: bool, patch?: array<string, int>, reason?: string}
 */
function krv_rko_tbank_seen( array $bodies ): array {
	static $cached = null;
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$page = krv_rko_load_source( 'https://www.tbank.ru/static/documents/business-tariffs-all.pdf', $bodies );
	if ( ! $page['ok'] ) {
		$cached = krv_rko_fail( 'PDF Т-Банка не открылся' );
		return $cached;
	}
	$text = $page['text'];
	$need = array( 'Простой', 'Продвинутый', 'Профессиональный', '490 ₽', '1 990 ₽', '4 990 ₽', 'до 150 000', 'до 300 000', 'до 500 000' );
	foreach ( $need as $needle ) {
		if ( mb_strpos( $text, $needle ) === false ) {
			$cached = krv_rko_fail( 'в PDF Т-Банка не нашёл «' . $needle . '»' );
			return $cached;
		}
	}
	$cached = array( 'ok' => true, 'patch' => array() );
	return $cached;
}

/**
 * @param array<string, mixed> $tariff
 * @return mixed
 */
function krv_rko_get_path( array $tariff, string $path ) {
	$cursor = $tariff;
	foreach ( explode( '.', $path ) as $part ) {
		if ( ! is_array( $cursor ) || ! array_key_exists( $part, $cursor ) ) {
			return null;
		}
		$cursor = $cursor[ $part ];
	}
	return $cursor;
}

/**
 * @param array<string, mixed> $tariff
 * @param mixed                $value
 */
function krv_rko_set_path( array &$tariff, string $path, $value ): void {
	$parts = explode( '.', $path );
	$ref   = &$tariff;
	foreach ( $parts as $i => $part ) {
		if ( $i === count( $parts ) - 1 ) {
			$ref[ $part ] = $value;
			return;
		}
		if ( ! isset( $ref[ $part ] ) || ! is_array( $ref[ $part ] ) ) {
			$ref[ $part ] = array();
		}
		$ref = &$ref[ $part ];
	}
}

add_action(
	'init',
	static function (): void {
		if ( wp_next_scheduled( 'krv_rko_daily_refresh' ) ) {
			return;
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'krv_rko_daily_refresh' );
	}
);

add_action(
	'krv_rko_daily_refresh',
	static function (): void {
		krv_rko_run_refresh();
	}
);
