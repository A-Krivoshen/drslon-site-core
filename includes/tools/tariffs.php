<?php
/**
 * Seed tariffs. Numbers copied from official pages and PDFs on 2026-12-03.
 * The daily job may replace a number only when the same page still parses.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

/**
 * @return array{rev: int, checked: string, tariffs: list<array<string, mixed>>}
 */
function krv_rko_default_bundle(): array {
	$day = '2026-12-03';
	return array(
		'rev'     => 1,
		'checked' => $day,
		'tariffs' => array(
			krv_rko_tariff(
				'sber-prime-min',
				'Сбер',
				'Бизнес Прайм, минимальные лимиты',
				'https://www.sberbank.ru/common/img/uploaded/mmb/tariffs/business_prime_s_01102026.pdf',
				array(
					'https://www.sberbank.ru/common/img/uploaded/mmb/tariffs/business_prime_s_01102026.pdf',
					'https://www.sberbank.ru/ru/s_m_business/sbo',
				),
				$day,
				array( 'type' => 'threshold', 'lt' => 50000, 'below' => 490, 'else' => 0 ),
				array( 'type' => 'free_then', 'free' => 5, 'each' => 129 ),
				array( 'type' => 'free_then_percent', 'free' => 500000, 'percent' => 2.5, 'plus' => 0 ),
				null,
				array(
					'Исходящие считаю как платежи в другой банк: после 5 штук по 129 ₽. Внутри Сбера сверх лимита бесплатно, это в сумму не входит.',
					'Перевод себе считаю по ставке внутри Сбера: 500 000 ₽ без комиссии, дальше 2,5%. В другие банки на странице 3,5%.',
					'Первый месяц за 0 ₽ новому клиенту в сумму не входит.',
					'Снятие наличных в описании минимального модуля не нашёл.',
				)
			),
			krv_rko_tariff(
				'alfa-percent',
				'Альфа-Банк',
				'1% с поступлений',
				'https://alfabank.ru/sme/raschetnyj-schet/tariffs',
				array( 'https://alfabank.ru/sme/raschetnyj-schet/tariffs' ),
				$day,
				array(
					'type'  => 'percent_band',
					'bands' => array(
						array( 'to' => 750000, 'percent' => 1 ),
						array( 'to' => 2000000, 'percent' => 2.25 ),
						array( 'to' => null, 'percent' => 3.5 ),
					),
				),
				array( 'type' => 'free' ),
				array( 'type' => 'free_then_percent', 'free' => 2000000, 'percent' => 2.5, 'plus' => 99 ),
				null,
				array(
					'Первая таблица на странице тарифов. Переводы юрлицам и ИП по РФ в интернет-банке бесплатно.',
					'Себе на свой счёт: до 2 млн ₽ бесплатно, дальше 2,5% и 99 ₽ за один перевод.',
					'Имя тарифа в текстовой выгрузке не подписано, сверьте блок на странице банка.',
				)
			),
			krv_rko_tariff(
				'alfa-under-1m',
				'Альфа-Банк',
				'0 ₽ при поступлениях менее 1 млн',
				'https://alfabank.ru/sme/raschetnyj-schet/tariffs',
				array( 'https://alfabank.ru/sme/raschetnyj-schet/tariffs' ),
				$day,
				array( 'type' => 'threshold', 'lt' => 1000000, 'below' => 0, 'else' => 990 ),
				array( 'type' => 'free_then', 'free' => 3, 'each' => 149 ),
				array( 'type' => 'free_then_percent', 'free' => 100000, 'percent' => 2.5, 'plus' => 149 ),
				null,
				array(
					'Вторая таблица: бесплатно при поступлениях менее 1 млн ₽ в месяц, 990 ₽ если больше. Ровно 1 млн на странице не назван, здесь это уже 990 ₽.',
					'Платежи: первые 3 бесплатно, дальше 149 ₽. Себе на счёт: до 100 000 ₽ бесплатно, дальше 2,5% и 149 ₽ за перевод.',
				)
			),
			krv_rko_tariff(
				'alfa-fast',
				'Альфа-Банк',
				'Быстрое развитие',
				'https://alfabank.ru/sme/raschetnyj-schet/tariffs',
				array( 'https://alfabank.ru/sme/raschetnyj-schet/tariffs' ),
				$day,
				array( 'type' => 'fixed', 'rub' => 1990 ),
				array( 'type' => 'free_then', 'free' => 25, 'each' => 59 ),
				array( 'type' => 'free_then_percent', 'free' => 300000, 'percent' => 1.6, 'plus' => 59 ),
				null,
				array(
					'В калькуляторе постоянная цена 1 990 ₽. Первые 6 месяцев на странице 995 ₽, это скидка, в сумму не входит.',
					'Себе на счёт: до 300 000 ₽ бесплатно, дальше 1,6% и 59 ₽ за перевод.',
				)
			),
			krv_rko_tariff(
				'alfa-active',
				'Альфа-Банк',
				'Активные расчёты',
				'https://alfabank.ru/sme/raschetnyj-schet/tariffs',
				array( 'https://alfabank.ru/sme/raschetnyj-schet/tariffs' ),
				$day,
				array( 'type' => 'fixed', 'rub' => 3990 ),
				array( 'type' => 'free_then', 'free' => 50, 'each' => 49 ),
				array( 'type' => 'free_then_percent', 'free' => 500000, 'percent' => 1.4, 'plus' => 0 ),
				null,
				array(
					'Постоянная цена 3 990 ₽. Первые 6 месяцев на странице 1 995 ₽, в сумму не входит.',
					'Себе на счёт: до 500 000 ₽ бесплатно, дальше 1,4%. Фикс за перевод в этой строке не указан.',
				)
			),
			krv_rko_tariff(
				'tbank-simple',
				'Т-Банк',
				'Простой',
				'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
				array(
					'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
					'https://www.tbank.ru/business/account/ip/',
				),
				$day,
				array( 'type' => 'fixed_idle', 'rub' => 490 ),
				array( 'type' => 'free_then', 'free' => 0, 'each' => 49 ),
				null,
				null,
				array(
					'490 ₽ в месяц. 0 ₽, если за месяц не было операций. Траты по бизнес-карте от 150 000 ₽ тоже обнуляют плату, в калькуляторе такой графы нет.',
					'Платёж в другой банк 49 ₽. Внутри Т-Банка бесплатно, здесь все исходящие идут как внешние.',
					'Себе на дебетовую карту без доп. сервиса по PDF: 150 000 ₽. На странице продукта написано до 400 000 ₽, это уже с кредитной картой.',
					'Дальше снятие и перевод себе вместе: до 400 000 ₽ сверх лимита 1,5% + 99 ₽, до 1 млн 5% + 99 ₽, выше 15% + 99 ₽. 99 ₽ один раз за операцию.',
					'Первые 2 месяца за 0 ₽ и обещание «навсегда» на карточке в сумму не входят.',
				),
				array(
					'pool' => 'self_cash',
					'side' => array(
						'free'   => 150000,
						'plus'   => 99,
						'slices' => array(
							array( 'to' => 400000, 'percent' => 1.5 ),
							array( 'to' => 1000000, 'percent' => 5 ),
							array( 'to' => null, 'percent' => 15 ),
						),
					),
				)
			),
			krv_rko_tariff(
				'tbank-advanced',
				'Т-Банк',
				'Продвинутый',
				'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
				array(
					'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
					'https://www.tbank.ru/business/account/ip/',
				),
				$day,
				array( 'type' => 'fixed', 'rub' => 1990 ),
				array( 'type' => 'free_then', 'free' => 0, 'each' => 29 ),
				null,
				null,
				array(
					'1 990 ₽. Ноль только если покупки по бизнес-карте от 400 000 ₽, этой графы в калькуляторе нет.',
					'Внешний платёж 29 ₽. Себе на дебетовую без сервиса по PDF 300 000 ₽. На странице продукта до 700 000 ₽.',
					'Сверх лимита, вместе со снятием: до 400 000 ₽ по 1% + 79 ₽, до 2 млн по 5% + 79 ₽, выше 15% + 79 ₽.',
				),
				array(
					'pool' => 'self_cash',
					'side' => array(
						'free'   => 300000,
						'plus'   => 79,
						'slices' => array(
							array( 'to' => 400000, 'percent' => 1 ),
							array( 'to' => 2000000, 'percent' => 5 ),
							array( 'to' => null, 'percent' => 15 ),
						),
					),
				)
			),
			krv_rko_tariff(
				'tbank-pro',
				'Т-Банк',
				'Профессиональный',
				'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
				array(
					'https://www.tbank.ru/static/documents/business-tariffs-all.pdf',
					'https://www.tbank.ru/business/account/ip/',
				),
				$day,
				array( 'type' => 'fixed', 'rub' => 4990 ),
				array( 'type' => 'free_then', 'free' => 0, 'each' => 19 ),
				null,
				null,
				array(
					'4 990 ₽ по PDF. Зачёркнутые 2 495 ₽ на карточке в сумму не входят.',
					'Внешний платёж 19 ₽. Себе на дебетовую без сервиса 500 000 ₽. На странице продукта до 1 000 000 ₽.',
					'Сверх лимита: до 800 000 ₽ по 1% + 59 ₽, до 2 млн по 5% + 59 ₽, выше 15% + 59 ₽.',
				),
				array(
					'pool' => 'self_cash',
					'side' => array(
						'free'   => 500000,
						'plus'   => 59,
						'slices' => array(
							array( 'to' => 800000, 'percent' => 1 ),
							array( 'to' => 2000000, 'percent' => 5 ),
							array( 'to' => null, 'percent' => 15 ),
						),
					),
				)
			),
			krv_rko_tariff(
				'tochka-zero',
				'Точка',
				'Ноль',
				'https://tochka.com/tariffs/ip/',
				array(
					'https://tochka.com/tariffs/ip/',
					'https://tochka.com/links/tariffs/bank-tochka/update-20261201/',
				),
				$day,
				array( 'type' => 'fixed', 'rub' => 0 ),
				array( 'type' => 'free_then', 'free' => 5, 'each' => 150 ),
				array( 'type' => 'step', 'free' => 150000, 'step' => 15000, 'fee' => 500 ),
				array( 'type' => 'step', 'free' => 0, 'step' => 10000, 'fee' => 350 ),
				array(
					'Только для ИП, с регистрации которого прошло не больше 90 дней. Без этой галочки тариф не соревнуется.',
					'Платежи клиентам Точки и в бюджет на странице бесплатны. Здесь исходящие идут как платежи ИП и юрлицам: 5 бесплатно, дальше 150 ₽.',
				),
				array( 'when' => 'new_ip_90' )
			),
			krv_rko_tariff(
				'tochka-start',
				'Точка',
				'Начало',
				'https://tochka.com/tariffs/ip/',
				array(
					'https://tochka.com/tariffs/ip/',
					'https://tochka.com/links/tariffs/bank-tochka/update-20261201/',
				),
				$day,
				array( 'type' => 'fixed_idle', 'rub' => 950 ),
				array( 'type' => 'free_then', 'free' => 30, 'each' => 75 ),
				array( 'type' => 'step', 'free' => 400000, 'step' => 75000, 'fee' => 2100 ),
				array( 'type' => 'step', 'free' => 50000, 'step' => 50000, 'fee' => 1500 ),
				array(
					'950 ₽, либо 0 ₽, если за месяц не было ни поступлений, ни платежей, ни переводов, ни снятия.',
					'Себе: до 400 000 ₽ бесплатно, дальше 2 100 ₽ за каждые начатые 75 000 ₽.',
				)
			),
			krv_rko_tariff(
				'tochka-growth',
				'Точка',
				'Развитие',
				'https://tochka.com/tariffs/ip/',
				array( 'https://tochka.com/tariffs/ip/' ),
				$day,
				array( 'type' => 'fixed_idle', 'rub' => 4200 ),
				array( 'type' => 'free_then', 'free' => 60, 'each' => 50 ),
				array( 'type' => 'step', 'free' => 1000000, 'step' => 150000, 'fee' => 3300 ),
				array( 'type' => 'step', 'free' => 300000, 'step' => 100000, 'fee' => 2500 ),
				array(
					'На карточке зачёркнуто 4 200 ₽ и для новых клиентов первые 3 месяца 0 ₽. В калькуляторе постоянные 4 200 ₽.',
					'Себе: до 1 млн ₽ бесплатно, дальше 3 300 ₽ за каждые начатые 150 000 ₽.',
				)
			),
			krv_rko_tariff(
				'tochka-all',
				'Точка',
				'Можно всё',
				'https://tochka.com/tariffs/ip/',
				array(
					'https://tochka.com/tariffs/ip/',
					'https://tochka.com/links/tariffs/bank-mozhno-vse/update-20261201/',
				),
				$day,
				array( 'type' => 'fixed_idle', 'rub' => 8000 ),
				array( 'type' => 'free_then', 'free' => 200, 'each' => 40 ),
				array( 'type' => 'step', 'free' => 2000000, 'step' => 150000, 'fee' => 3300 ),
				array( 'type' => 'step', 'free' => 300000, 'step' => 100000, 'fee' => 2500 ),
				array(
					'Постоянная цена на карточке 8 000 ₽. 2 400 ₽ это скидка 70% новым клиентам до 6 месяцев, акция до 22 декабря 2026, в сумму не входит.',
				)
			),
			krv_rko_tariff(
				'vtb-percent',
				'ВТБ',
				'Простой процент',
				'https://www.vtb.ru/malyj-biznes/otkryt-schet/pakety-uslug/prostoy-procent/',
				array(
					'https://www.vtb.ru/malyj-biznes/otkryt-schet/pakety-uslug/prostoy-procent/',
					'https://www.vtb.ru/malyj-biznes/tarify-i-komissii/paket-uslug/',
				),
				$day,
				array(
					'type'          => 'percent_band',
					'zero_if_zero'  => true,
					'bands'         => array(
						array( 'to' => 1000000, 'percent' => 1 ),
						array( 'to' => 3000000, 'percent' => 2 ),
						array( 'to' => null, 'percent' => 3 ),
					),
				),
				array( 'type' => 'free' ),
				array( 'type' => 'free' ),
				array(
					'type' => 'percent_band_min',
					'min'  => 500,
					'bands' => array(
						array( 'to' => 600000, 'percent' => 2 ),
						array( 'to' => 1500000, 'percent' => 3.5 ),
						array( 'to' => 3000000, 'percent' => 7 ),
						array( 'to' => null, 'percent' => 10 ),
					),
				),
				array(
					'Без входящего оборота обслуживание 0 ₽. Иначе одна ставка на всю сумму поступлений: 1% до 1 млн, 2% до 3 млн, 3% выше.',
					'Платежи в другие банки и клиентам ВТБ бесплатно. Себе на свои счета и карты внутри ВТБ бесплатно.',
					'Снятие считаю по банкоматам и кассе ВТБ. Чужие банкоматы дороже, в сумму не входят.',
				)
			),
		),
	);
}

/**
 * @param array<string, mixed>       $monthly
 * @param array<string, mixed>       $payments
 * @param array<string, mixed>|null  $self
 * @param array<string, mixed>|null  $cash
 * @param list<string>               $sources
 * @param list<string>               $notes
 * @param array<string, mixed>       $extra
 * @return array<string, mixed>
 */
function krv_rko_tariff( string $id, string $bank, string $name, string $source, array $sources, string $checked, array $monthly, array $payments, ?array $self, ?array $cash, array $notes, array $extra = array() ): array {
	$row = array(
		'id'           => $id,
		'bank'         => $bank,
		'name'         => $name,
		'source'       => $source,
		'sources'      => $sources,
		'checked'      => $checked,
		'needs_review' => false,
		'review_reason'=> '',
		'monthly'      => $monthly,
		'payments'     => $payments,
		'self'         => $self,
		'cash'         => $cash,
		'notes'        => $notes,
		'when'         => '',
		'pool'         => '',
		'side'         => null,
	);
	foreach ( $extra as $key => $value ) {
		$row[ $key ] = $value;
	}
	return $row;
}

/**
 * Public bank links. Alfa opens an account. The others point at official tariff pages.
 *
 * @return list<array{bank: string, label: string, url: string, mode: string}>
 */
function krv_rko_default_links(): array {
	return array(
		array(
			'bank'  => 'Альфа-Банк',
			'label' => 'Открыть счёт',
			'url'   => 'https://krivoshein.site/alfa',
			'mode'  => 'open',
		),
		array(
			'bank'  => 'Сбер',
			'label' => 'Тарифы Сбера',
			'url'   => 'https://www.sberbank.ru/ru/s_m_business/sbo',
			'mode'  => 'page',
		),
		array(
			'bank'  => 'Т-Банк',
			'label' => 'Тарифы Т-Банка',
			'url'   => 'https://www.tbank.ru/business/account/ip/',
			'mode'  => 'page',
		),
		array(
			'bank'  => 'Точка',
			'label' => 'Тарифы Точки',
			'url'   => 'https://tochka.com/tariffs/ip/',
			'mode'  => 'page',
		),
		array(
			'bank'  => 'ВТБ',
			'label' => 'Тарифы ВТБ',
			'url'   => 'https://www.vtb.ru/malyj-biznes/otkryt-schet/pakety-uslug/prostoy-procent/',
			'mode'  => 'page',
		),
	);
}
