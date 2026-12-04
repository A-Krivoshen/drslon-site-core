<?php
/**
 * Public shortcodes, REST, assets and the tariff admin screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function krv_tools_page_has( string $tag ): bool {
	if ( ! is_singular() ) {
		return false;
	}
	$post = get_post();
	return $post instanceof WP_Post && has_shortcode( (string) $post->post_content, $tag );
}

function krv_tools_is_check_page(): bool {
	return krv_tools_page_has( 'krv_move_check' ) || krv_tools_page_has( 'krv_wp_vuln' );
}

add_action(
	'wp',
	static function (): void {
		if ( ! krv_tools_is_check_page() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}
);

add_filter(
	'body_class',
	static function ( $classes ) {
		if ( krv_tools_page_has( 'krv_rko_calc' ) || krv_tools_is_check_page() ) {
			$classes[] = 'krv-tool-page';
			$classes[] = 'krv-tools-page';
		}
		return $classes;
	}
);

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		if ( is_admin() ) {
			return;
		}
		$rko  = krv_tools_page_has( 'krv_rko_calc' );
		$move = krv_tools_page_has( 'krv_move_check' );
		$wp   = krv_tools_page_has( 'krv_wp_vuln' );
		if ( ! $rko && ! $move && ! $wp ) {
			return;
		}
		$plugin = DRSLON_SITE_CORE_DIR . 'drslon-site-core.php';
		$css    = DRSLON_SITE_CORE_DIR . 'assets/css/krv-tools.css';
		$dark   = DRSLON_SITE_CORE_DIR . 'assets/css/krv-ui-dark.css';
		$shell  = DRSLON_SITE_CORE_DIR . 'assets/css/service-page-shell.css';
		if ( file_exists( $shell ) ) {
			wp_enqueue_style( 'drslon-service-page-shell', plugins_url( 'assets/css/service-page-shell.css', $plugin ), array(), (string) filemtime( $shell ) );
		}
		if ( file_exists( $css ) ) {
			wp_enqueue_style( 'drslon-krv-tools', plugins_url( 'assets/css/krv-tools.css', $plugin ), array( 'drslon-service-page-shell' ), (string) filemtime( $css ) );
		}
		if ( file_exists( $dark ) ) {
			wp_enqueue_style( 'drslon-krv-ui-dark', plugins_url( 'assets/css/krv-ui-dark.css', $plugin ), array( 'drslon-krv-tools' ), (string) filemtime( $dark ) );
		}
		if ( $rko ) {
			$js = DRSLON_SITE_CORE_DIR . 'assets/js/rko-calc.js';
			wp_enqueue_script( 'drslon-rko-calc', plugins_url( 'assets/js/rko-calc.js', $plugin ), array(), (string) filemtime( $js ), true );
		}
		if ( $move || $wp ) {
			$js = DRSLON_SITE_CORE_DIR . 'assets/js/krv-check.js';
			wp_enqueue_script( 'drslon-krv-check', plugins_url( 'assets/js/krv-check.js', $plugin ), array(), (string) filemtime( $js ), true );
			wp_localize_script(
				'drslon-krv-check',
				'krvTools',
				array(
					'root'  => esc_url_raw( rest_url( 'krv-tools/v1/' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			);
		}
	},
	21
);

add_action(
	'wp_head',
	static function (): void {
		if ( is_admin() || ( ! krv_tools_page_has( 'krv_rko_calc' ) && ! krv_tools_is_check_page() ) ) {
			return;
		}
		if ( function_exists( 'krv_rsya_reco_enabled' ) && ! krv_rsya_reco_enabled() ) {
			return;
		}
		echo "<script>window.yaContextCb=window.yaContextCb||[];</script>\n";
	},
	30
);

function krv_tools_client_ip(): string {
	$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	if ( krv_tools_ip_is_public( $remote ) ) {
		return $remote;
	}
	foreach ( array( 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $key ) {
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			continue;
		}
		$part = trim( explode( ',', $_SERVER[ $key ] )[0] );
		if ( filter_var( $part, FILTER_VALIDATE_IP ) && krv_tools_ip_is_public( $part ) ) {
			return $part;
		}
	}
	return $remote !== '' ? $remote : '0';
}

function krv_tools_rate_ok(): bool {
	$key  = 'krv_rl_' . md5( krv_tools_client_ip() );
	$hit  = get_transient( $key );
	$now  = time();
	$count = 0;
	$start = $now;
	if ( is_array( $hit ) ) {
		$count = (int) ( $hit['n'] ?? 0 );
		$start = (int) ( $hit['t'] ?? $now );
	}
	if ( $now - $start > 600 ) {
		$count = 0;
		$start = $now;
	}
	$count++;
	set_transient( $key, array( 'n' => $count, 't' => $start ), 600 );
	return $count <= 10;
}

function krv_tools_rest_permission(): bool {
	$nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? (string) $_SERVER['HTTP_X_WP_NONCE'] : '';
	return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
}

add_filter(
	'rest_pre_dispatch',
	static function ( $result, $server, $request ) {
		unset( $server );
		if ( ! $result instanceof WP_Error || $result->get_error_code() !== 'dstk_rest_forbidden' ) {
			return $result;
		}
		if ( ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( $route !== '/krv-tools/v1/move' && $route !== '/krv-tools/v1/wpvuln' ) {
			return $result;
		}
		return null;
	},
	11,
	3
);

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'krv-tools/v1',
			'/move',
			array(
				'methods'             => 'POST',
				'callback'            => 'krv_tools_rest_move',
				'permission_callback' => 'krv_tools_rest_permission',
			)
		);
		register_rest_route(
			'krv-tools/v1',
			'/wpvuln',
			array(
				'methods'             => 'POST',
				'callback'            => 'krv_tools_rest_wpvuln',
				'permission_callback' => 'krv_tools_rest_permission',
			)
		);
	}
);

/**
 * @return WP_REST_Response|WP_Error
 */
function krv_tools_rest_move( WP_REST_Request $request ) {
	return krv_tools_rest_run( 'move', $request, 'krv_tools_move_check' );
}

/**
 * @return WP_REST_Response|WP_Error
 */
function krv_tools_rest_wpvuln( WP_REST_Request $request ) {
	return krv_tools_rest_run( 'wpvuln', $request, 'krv_tools_wpvuln_check' );
}

/**
 * @param callable(string): array<string, mixed> $runner
 * @return WP_REST_Response|WP_Error
 */
function krv_tools_rest_run( string $kind, WP_REST_Request $request, callable $runner ) {
	if ( ! krv_tools_rate_ok() ) {
		return new WP_Error( 'krv_rate', 'Слишком много проверок с этого адреса. Подождите около десяти минут.', array( 'status' => 429 ) );
	}
	$raw = trim( (string) $request->get_param( 'url' ) );
	if ( strlen( $raw ) > 300 ) {
		return new WP_Error( 'krv_url', 'Слишком длинный адрес.', array( 'status' => 400 ) );
	}
	$assess = krv_tools_assess_url( $raw, krv_tools_own_literal_ips() );
	$cache_key = '';
	if ( $assess['ok'] ) {
		$cache_key = 'krv_chk_' . md5( $kind . '|' . strtolower( $assess['host'] ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$response = new WP_REST_Response( $cached, 200 );
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}
	}
	$result = $runner( $raw );
	if ( $cache_key !== '' && ! empty( $result['ok'] ) ) {
		set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );
	}
	$response = new WP_REST_Response( $result, ! empty( $result['ok'] ) || isset( $result['items'] ) ? 200 : 400 );
	if ( empty( $result['ok'] ) && empty( $result['items'] ) ) {
		$response->set_status( 400 );
	}
	$response->header( 'Cache-Control', 'no-store' );
	return $response;
}

function krv_tools_rsya(): string {
	if ( ! function_exists( 'krv_service_page_render_rsya_block' ) ) {
		return '';
	}
	ob_start();
	krv_service_page_render_rsya_block();
	return (string) ob_get_clean();
}

/**
 * Public copy of the bundle. Alfa transitions on the page use the account link.
 * The stored tariff option keeps the official page for the daily check.
 *
 * @return array<string, mixed>
 */
function krv_rko_public_bundle(): array {
	$bundle = krv_rko_bundle();
	$links  = krv_rko_links();
	$alfa   = '';
	foreach ( $links as $link ) {
		if ( ( $link['bank'] ?? '' ) === 'Альфа-Банк' && ( $link['mode'] ?? '' ) === 'open' ) {
			$alfa = (string) $link['url'];
		}
	}
	if ( $alfa !== '' && ! empty( $bundle['tariffs'] ) && is_array( $bundle['tariffs'] ) ) {
		foreach ( $bundle['tariffs'] as $index => $tariff ) {
			if ( ! is_array( $tariff ) || ( $tariff['bank'] ?? '' ) !== 'Альфа-Банк' ) {
				continue;
			}
			$bundle['tariffs'][ $index ]['source']  = $alfa;
			$bundle['tariffs'][ $index ]['sources'] = array( $alfa );
		}
	}
	$bundle['links'] = $links;
	return $bundle;
}

function krv_rko_calc_shortcode(): string {
	$bundle    = krv_rko_public_bundle();
	$json      = wp_json_encode( $bundle, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	$alfa_url  = 'https://krivoshein.site/alfa';
	$alfa_name = 'Открыть счёт';
	foreach ( $bundle['links'] as $link ) {
		if ( is_array( $link ) && ( $link['bank'] ?? '' ) === 'Альфа-Банк' && ( $link['mode'] ?? '' ) === 'open' ) {
			$alfa_url  = (string) $link['url'];
			$alfa_name = (string) $link['label'];
		}
	}
	ob_start();
	?>
	<div class="krv-tools krv-service-page" data-krv-rko>
		<p class="krv-tools__lead">Прикиньте, сколько в месяц съест расчётный счёт: обслуживание, платежи в другие банки, перевод себе на карту и снятие, если ставка написана открыто. Цифры с сайтов банков. Акции первых месяцев в сумму не входят. Озон не включил: его страница тарифов снаружи не открылась. У ВТБ пакет «На старте» тоже не включил: рядом написано и «бесплатно», и 490 ₽ при обороте меньше 50 000 ₽, одну формулу из этого не собрать.</p>
		<form class="krv-rko__form">
			<div class="krv-rko__presets" role="group" aria-label="Готовые примеры">
				<button type="button" data-preset="freelance">Фрилансер</button>
				<button type="button" data-preset="shop">Маленький магазин</button>
				<button type="button" data-preset="active">Активный ИП</button>
			</div>
			<label>Поступления за месяц
				<span class="krv-rko__field"><input name="receipts" inputmode="numeric" autocomplete="off" value="80 000"><span>₽</span></span>
			</label>
			<label>Исходящие платежи
				<span class="krv-rko__field"><input name="payments" inputmode="numeric" autocomplete="off" value="8"><span>шт.</span></span>
			</label>
			<label>Перевод себе на карту
				<span class="krv-rko__field"><input name="self" inputmode="numeric" autocomplete="off" value="50 000"><span>₽</span></span>
			</label>
			<label>Снятие наличных
				<span class="krv-rko__field"><input name="cash" inputmode="numeric" autocomplete="off" value="0"><span>₽</span></span>
			</label>
			<label class="krv-tools__check"><input type="checkbox" name="new_ip"> ИП открыто меньше 90 дней</label>
			<button type="submit">Посчитать</button>
		</form>
		<p class="krv-tools__assume">Исходящие считаю как платежи в другой банк: так обычно дороже. Перевод себе, если банк делит ставки, беру по внутреннему тарифу. Снятие добавляю только там, где ставка есть в открытом описании. Цифры никуда не отправляются, счёт идёт в браузере.</p>
		<p class="krv-rko__updated" data-krv-rko-updated></p>
		<div class="krv-rko__out" data-krv-rko-out></div>
		<article class="krv-rko__bank">
			<span class="krv-rko__mark" style="background:#c4122f;color:#fff">А</span>
			<div>
				<h3>Альфа-Банк</h3>
				<a class="krv-rko__open" href="<?php echo esc_url( $alfa_url ); ?>" rel="nofollow sponsored noopener" target="_blank"><?php echo esc_html( $alfa_name ); ?></a>
			</div>
		</article>
		<p class="krv-tools__note">Перед открытием счёта сверьте тариф у банка. Как устроен порог на практике: <a href="https://krivoshein.site/sberbiznes-praym-s-1-oktyabrya-0-tolko-pri-postupleniyah-vyshe-50-tysyach/">СберБизнес Прайм и порог 50 000 ₽</a>. <a href="https://krivoshein.site/alfa-bank-schet-ip/">Подробнее</a>.</p>
		<div class="krv-rko__dock" data-krv-rko-dock hidden></div>
		<script type="application/json" data-krv-rko-json><?php echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_* escapes HTML. ?></script>
		<?php echo krv_tools_faq( krv_rko_faq() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php echo krv_tools_cta( 'Если тариф на бумаге и в выписке не сходятся, напишите. Разберу условия и скажу, что менять.', 'https://krivoshein.site/ceny/', 'Цены', 'https://krivoshein.site/contacts/', 'Написать' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php echo krv_tools_rsya(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

function krv_move_check_shortcode(): string {
	ob_start();
	?>
	<div class="krv-tools krv-service-page" data-krv-check="move">
		<p class="krv-tools__lead">Перед сменой хостинга посмотрите, что отвалится: адрес, почта, сертификат, редиректы и сжатие. Это обычные запросы, без подбора и без входа в панель.</p>
		<form class="krv-tools__form krv-tools__form--one">
			<label>Домен <input name="url" inputmode="url" placeholder="example.com" required></label>
			<button type="submit">Проверить</button>
		</form>
		<div class="krv-check__out" data-krv-check-out aria-live="polite"></div>
		<?php
		echo krv_tools_faq(
			array(
				array( 'Зачем снижать TTL?', 'Пока TTL большой, часть посетителей ещё сутки ходит на старый адрес.' ),
				array( 'Почему жёлтым пункт про другие сети?', 'Если check-host.net не ответил быстро, этот пункт жёлтый. Остальное я смотрю сам.' ),
				array( 'Можно проверить чужой сайт?', 'Да, публичный. Внутренние адреса и IP этого сервера, набранный цифрами, не открываю.' ),
				array( 'Что отсюда не видно?', 'Панель хостинга, базу и всё, что отдаётся только после входа.' ),
				array( 'Куда писать, если красное?', 'На цены и в контакты. Перенесу сайт так, чтобы он не лежал.' ),
			)
		);
		echo krv_tools_cta(
			'Помогу переехать без простоя.',
			'https://krivoshein.site/ceny/',
			'Цены',
			'https://krivoshein.site/contacts/',
			'Написать'
		);
		?>
		<p class="krv-tools__note">Как это выглядит, когда хостинг уже лёг: <a href="https://krivoshein.site/beget-cyberattack-2026/">Beget</a>, <a href="https://krivoshein.site/firstvds-vmmanager-6-vzlom/">FirstVDS</a>, <a href="https://krivoshein.site/activecloud-cyberattack-2026/">ActiveCloud</a>.</p>
		<?php echo krv_tools_rsya(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

function krv_wp_vuln_shortcode(): string {
	ob_start();
	?>
	<div class="krv-tools krv-service-page" data-krv-check="wpvuln">
		<p class="krv-tools__lead">Смотрю только то, что сайт и так отдаёт всем: версию, тему и плагины в коде страницы. Дальше сверяю с открытой базой WPVulnerability. Скрытый плагин так не найти.</p>
		<form class="krv-tools__form krv-tools__form--one">
			<label>Адрес сайта <input name="url" inputmode="url" placeholder="https://example.com" required></label>
			<button type="submit">Проверить</button>
		</form>
		<div class="krv-check__out" data-krv-check-out aria-live="polite"></div>
		<p class="krv-tools__note">Видно не всё. Пустой список не значит, что дыр нет. Номера беру только из ответа базы, свои не добавляю.</p>
		<?php
		echo krv_tools_faq(
			array(
				array( 'Это взлом?', 'Нет. Открываю главную и те readme, которые уже светятся в HTML.' ),
				array( 'Почему пусто?', 'Версию и плагины можно спрятать. Тогда я честно пишу, что снаружи их нет.' ),
				array( 'Откуда номера CVE?', 'Из ответа wpvulnerability.net, как есть. Рядом ссылка на запись.' ),
				array( 'Что делать с красным?', 'Обновить ядро, тему или плагин до версии, где дыру закрыли, или снять то, чем не пользуетесь.' ),
				array( 'Как часто можно проверять?', 'С одного адреса не больше 10 раз за 10 минут. База уязвимостей кэшируется не дольше суток.' ),
			)
		);
		echo krv_tools_cta(
			'Могу взять WordPress на обслуживание: обновления, бэкапы и разбор таких списков.',
			'https://krivoshein.site/ceny/',
			'Цены',
			'https://krivoshein.site/category/wordpress/',
			'Заметки про WordPress'
		);
		echo krv_tools_rsya();
		?>
	</div>
	<?php
	return (string) ob_get_clean();
}

/**
 * @return list<array{0: string, 1: string}>
 */
function krv_rko_faq(): array {
	return array(
		array( 'Почему сумма не сходится с калькулятором банка?', 'Я считаю исходящие как платежи в другой банк и перевод себе по внутренней ставке, если банк их делит. Снятие добавляю только там, где ставка написана открыто.' ),
		array( 'Откуда цифры?', 'Под каждым тарифом ссылка на страницу банка и дата сверки. Чего на странице не было, того в списке нет.' ),
		array( 'Что с акциями?', 'Первый месяц за ноль и скидка новичкам в расчёт не входят. Иначе цифра красивая только на входе.' ),
		array( 'Как часто обновляется?', 'Раз в сутки страница банка открывается заново. Если цифру нельзя прочитать однозначно, остаётся прежняя, а на карточке появляется пометка «Тариф уточняется».' ),
		array( 'Это оферта?', 'Нет. Перед открытием счёта сверьте тариф у банка.' ),
	);
}

/**
 * @param list<array{0: string, 1: string}> $pairs
 */
function krv_tools_faq( array $pairs ): string {
	$html = '<section class="krv-tools__faq"><h2>Вопросы</h2>';
	foreach ( $pairs as $pair ) {
		$html .= '<details><summary>' . esc_html( $pair[0] ) . '</summary><p>' . esc_html( $pair[1] ) . '</p></details>';
	}
	return $html . '</section>';
}

function krv_tools_cta( string $text, string $primary, string $primary_label, string $secondary, string $secondary_label ): string {
	return '<aside class="krv-tools__cta"><p>' . esc_html( $text ) . '</p><p><a class="krv-tools__btn" href="' . esc_url( $primary ) . '">' . esc_html( $primary_label ) . '</a> <a href="' . esc_url( $secondary ) . '">' . esc_html( $secondary_label ) . '</a></p></aside>';
}

add_shortcode( 'krv_rko_calc', 'krv_rko_calc_shortcode' );
add_shortcode( 'krv_move_check', 'krv_move_check_shortcode' );
add_shortcode( 'krv_wp_vuln', 'krv_wp_vuln_shortcode' );

add_action(
	'admin_menu',
	static function (): void {
		add_management_page( 'Тарифы РКО', 'Тарифы РКО', 'manage_options', 'krv-rko', 'krv_rko_admin_page' );
	}
);

add_action(
	'admin_post_krv_rko_links',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		check_admin_referer( 'krv_rko_links' );
		$raw = isset( $_POST['krv_links'] ) ? wp_unslash( $_POST['krv_links'] ) : array();
		if ( ! is_array( $raw ) ) {
			wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=links-bad' ) );
			exit;
		}
		$modes = krv_rko_link_modes();
		$clean = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$bank  = isset( $row['bank'] ) ? trim( (string) $row['bank'] ) : '';
			$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
			$url   = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
			if ( ! isset( $modes[ $bank ] ) || ! krv_rko_link_label_ok( $label ) || ! krv_rko_link_url_ok( $url ) ) {
				wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=links-bad' ) );
				exit;
			}
			$clean[] = array(
				'bank'  => $bank,
				'label' => $label,
				'url'   => $url,
				'mode'  => $modes[ $bank ],
			);
		}
		if ( count( $clean ) !== count( $modes ) ) {
			wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=links-bad' ) );
			exit;
		}
		krv_rko_save_links( $clean );
		krv_rko_log_line( 'manual', 'Ссылки банков сохранены.' );
		wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=links-saved' ) );
		exit;
	}
);

add_action(
	'admin_post_krv_rko_save',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		check_admin_referer( 'krv_rko_save' );
		$raw = isset( $_POST['krv_rko_json'] ) ? wp_unslash( (string) $_POST['krv_rko_json'] ) : '';
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || empty( $decoded['tariffs'] ) || ! is_array( $decoded['tariffs'] ) ) {
			wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=bad' ) );
			exit;
		}
		foreach ( $decoded['tariffs'] as $tariff ) {
			if ( ! is_array( $tariff ) || empty( $tariff['id'] ) || empty( $tariff['source'] ) ) {
				wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=bad' ) );
				exit;
			}
			if ( stripos( (string) $tariff['source'], 'https://' ) !== 0 ) {
				wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=bad' ) );
				exit;
			}
		}
		$decoded['checked'] = gmdate( 'Y-m-d' );
		krv_rko_save_bundle( $decoded );
		krv_rko_log_line( 'manual', 'Тарифы сохранены вручную.' );
		wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=saved' ) );
		exit;
	}
);

add_action(
	'admin_post_krv_rko_refresh',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		check_admin_referer( 'krv_rko_refresh' );
		krv_rko_run_refresh();
		wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=refreshed' ) );
		exit;
	}
);

add_action(
	'admin_post_krv_rko_simulate',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Недостаточно прав.' );
		}
		check_admin_referer( 'krv_rko_simulate' );
		$before = krv_rko_bundle();
		krv_rko_run_refresh(
			array(
				'bodies' => array(
					'https://www.sberbank.ru/ru/s_m_business/sbo' => 'пустая страница',
					'https://www.sberbank.ru/common/img/uploaded/mmb/tariffs/business_prime_s_01102026.pdf' => 'пустая страница',
				),
				'force_mail' => true,
			)
		);
		$after = krv_rko_bundle();
		$same  = krv_rko_tariff_fees_same( $before, $after, 'sber-prime-min' );
		$restored = $after;
		foreach ( $restored['tariffs'] as $index => $tariff ) {
			if ( is_array( $tariff ) && ( $tariff['id'] ?? '' ) === 'sber-prime-min' ) {
				foreach ( $before['tariffs'] as $old ) {
					if ( is_array( $old ) && ( $old['id'] ?? '' ) === 'sber-prime-min' ) {
						$restored['tariffs'][ $index ] = $old;
					}
				}
			}
		}
		krv_rko_save_bundle( $restored );
		krv_rko_log_line( $same ? 'simulate' : 'error', $same ? 'Пустая страница Сбера: цифры не изменились, письмо запрошено, строку Сбера вернул как была.' : 'Симуляция изменила цифры Сбера, это ошибка. Строку вернул.' );
		wp_safe_redirect( admin_url( 'tools.php?page=krv-rko&krv=' . ( $same ? 'simulated' : 'simulate-bad' ) ) );
		exit;
	}
);

function krv_rko_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$bundle = krv_rko_bundle();
	$log    = get_option( 'krv_rko_log', array() );
	$flag   = isset( $_GET['krv'] ) ? sanitize_key( (string) $_GET['krv'] ) : '';
	echo '<div class="wrap"><h1>Тарифы РКО</h1>';
	$mail_failed = false;
	if ( is_array( $log ) ) {
		foreach ( $log as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$message = (string) ( $line['message'] ?? '' );
			if ( strpos( $message, 'Письмо ушло' ) !== false ) {
				$mail_failed = false;
			} elseif ( strpos( $message, 'Письмо' ) !== false && ( $line['level'] ?? '' ) === 'error' ) {
				$mail_failed = true;
			}
		}
	}
	if ( $mail_failed ) {
		echo '<div class="notice notice-warning"><p>Письмо о сверке тарифов не ушло: wp_mail не смог отправить почту. На сервере нет sendmail. Чтобы письма доходили, нужен почтовый транспорт, SMTP или системный sendmail. Почту я не ставил. Запись есть в журнале ниже.</p></div>';
	}
	if ( $flag === 'saved' ) {
		echo '<div class="updated"><p>Сохранил.</p></div>';
	} elseif ( $flag === 'bad' ) {
		echo '<div class="error"><p>JSON не подошёл. Нужны тарифы и ссылки https.</p></div>';
	} elseif ( $flag === 'refreshed' ) {
		echo '<div class="updated"><p>Сверка прошла. Смотрите журнал.</p></div>';
	} elseif ( $flag === 'simulated' ) {
		echo '<div class="updated"><p>Пустая страница не изменила цифры. Письмо запрошено.</p></div>';
	} elseif ( $flag === 'simulate-bad' ) {
		echo '<div class="error"><p>Симуляция тронула цифры. Набор вернул назад.</p></div>';
	} elseif ( $flag === 'links-saved' ) {
		echo '<div class="updated"><p>Ссылки сохранил.</p></div>';
	} elseif ( $flag === 'links-bad' ) {
		echo '<div class="error"><p>Ссылка не подошла. Нужен https, без коротких адресов счетов и без служебных пометок в тексте.</p></div>';
	}
	echo '<p>Дата пакета: ' . esc_html( (string) ( $bundle['checked'] ?? '' ) ) . '</p>';
	echo '<h2>Ссылки банков</h2>';
	echo '<p>У Альфы на сайте это кнопка. У остальных банков обычная ссылка на официальную страницу тарифов. Короткие адреса счетов не принимаю.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'krv_rko_links' );
	echo '<input type="hidden" name="action" value="krv_rko_links">';
	echo '<table class="widefat striped" style="max-width:960px"><thead><tr><th>Банк</th><th>Текст</th><th>Адрес</th></tr></thead><tbody>';
	foreach ( krv_rko_links() as $index => $link ) {
		echo '<tr><td>' . esc_html( (string) $link['bank'] ) . '<input type="hidden" name="krv_links[' . (int) $index . '][bank]" value="' . esc_attr( (string) $link['bank'] ) . '"></td>';
		echo '<td><input class="regular-text" type="text" name="krv_links[' . (int) $index . '][label]" value="' . esc_attr( (string) $link['label'] ) . '"></td>';
		echo '<td><input class="large-text" type="url" name="krv_links[' . (int) $index . '][url]" value="' . esc_attr( (string) $link['url'] ) . '"></td></tr>';
	}
	echo '</tbody></table>';
	submit_button( 'Сохранить ссылки' );
	echo '</form>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'krv_rko_save' );
	echo '<input type="hidden" name="action" value="krv_rko_save">';
	echo '<textarea name="krv_rko_json" rows="22" style="width:100%;font-family:ui-monospace,monospace;">' . esc_textarea( (string) wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</textarea>';
	submit_button( 'Сохранить тарифы' );
	echo '</form>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:12px;">';
	wp_nonce_field( 'krv_rko_refresh' );
	echo '<input type="hidden" name="action" value="krv_rko_refresh">';
	submit_button( 'Обновить сейчас', 'secondary', 'submit', false );
	echo '</form>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;">';
	wp_nonce_field( 'krv_rko_simulate' );
	echo '<input type="hidden" name="action" value="krv_rko_simulate">';
	submit_button( 'Проверить реакцию на пустую страницу', 'secondary', 'submit', false );
	echo '</form>';
	echo '<h2>Журнал</h2><ul>';
	if ( is_array( $log ) ) {
		foreach ( array_reverse( $log ) as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			echo '<li>' . esc_html( (string) ( $line['ts'] ?? '' ) . ' ' . (string) ( $line['level'] ?? '' ) . ' ' . (string) ( $line['message'] ?? '' ) ) . '</li>';
		}
	}
	echo '</ul></div>';
}
