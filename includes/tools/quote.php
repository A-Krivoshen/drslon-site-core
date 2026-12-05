<?php
/**
 * Pure RKO quote. No WordPress calls, so the CLI test can include it.
 *
 * The same rules live in assets/js/rko-calc.js. tests/rko-quote-test.php
 * checks that both sides return the same totals.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

/**
 * @param mixed $value
 */
function krv_rko_money( $value ): float {
	if ( is_string( $value ) ) {
		$value = str_replace( array( ' ', "\xc2\xa0" ), '', $value );
		$value = str_replace( ',', '.', $value );
	}
	if ( ! is_numeric( $value ) ) {
		return 0.0;
	}
	$n = (float) $value;
	if ( $n < 0 ) {
		return 0.0;
	}
	if ( $n > 1000000000000 ) {
		return 1000000000000.0;
	}
	return $n;
}

function krv_rko_ruble( float $n ): int {
	return (int) round( $n, 0, PHP_ROUND_HALF_UP );
}

/**
 * One rate on the whole amount. The first band whose ceiling fits wins.
 *
 * @param array<int, array{to: ?float, percent: float}> $bands
 */
function krv_rko_percent_band( float $amount, array $bands ): float {
	if ( $amount <= 0 || $bands === array() ) {
		return 0.0;
	}
	$rate = (float) $bands[ count( $bands ) - 1 ]['percent'];
	foreach ( $bands as $band ) {
		$to = $band['to'];
		if ( $to === null || $amount <= (float) $to ) {
			$rate = (float) $band['percent'];
			break;
		}
	}
	return $amount * $rate / 100.0;
}

/**
 * Marginal slices. `to` is the cumulative end of the slice. null means the rest.
 *
 * @param array<int, array{to: ?float, percent: float}> $slices
 */
function krv_rko_percent_slices( float $amount, array $slices ): float {
	$fee    = 0.0;
	$cursor = 0.0;
	$left   = $amount;
	foreach ( $slices as $slice ) {
		if ( $left <= 0 ) {
			break;
		}
		$to   = $slice['to'];
		$room = $to === null ? $left : max( 0.0, (float) $to - $cursor );
		$take = min( $left, $room );
		if ( $take <= 0 ) {
			continue;
		}
		$fee    += $take * (float) $slice['percent'] / 100.0;
		$cursor += $take;
		$left   -= $take;
	}
	return $fee;
}

/**
 * @param array<string, mixed> $rule
 */
function krv_rko_monthly( array $rule, float $receipts, bool $idle ): int {
	$type = (string) ( $rule['type'] ?? '' );
	if ( $type === 'fixed' ) {
		return krv_rko_ruble( (float) $rule['rub'] );
	}
	if ( $type === 'fixed_idle' ) {
		return $idle ? 0 : krv_rko_ruble( (float) $rule['rub'] );
	}
	if ( $type === 'threshold' ) {
		$lt = (float) $rule['lt'];
		return $receipts < $lt
			? krv_rko_ruble( (float) $rule['below'] )
			: krv_rko_ruble( (float) $rule['else'] );
	}
	if ( $type === 'percent_band' ) {
		if ( $receipts <= 0 && ! empty( $rule['zero_if_zero'] ) ) {
			return 0;
		}
		return krv_rko_ruble( krv_rko_percent_band( $receipts, $rule['bands'] ) );
	}
	return 0;
}

/**
 * @param array<string, mixed> $rule
 */
function krv_rko_payments( array $rule, float $count ): int {
	$type = (string) ( $rule['type'] ?? 'free' );
	if ( $type === 'free' ) {
		return 0;
	}
	if ( $type === 'free_then' ) {
		$paid = max( 0.0, $count - (float) $rule['free'] );
		return krv_rko_ruble( $paid * (float) $rule['each'] );
	}
	return 0;
}

/**
 * Step fee on the excess: each started step costs `fee`.
 */
function krv_rko_step( float $amount, float $free, float $step, float $fee ): float {
	if ( $amount <= $free || $step <= 0 ) {
		return 0.0;
	}
	$steps = (int) ceil( ( $amount - $free ) / $step - 1e-9 );
	return $steps * $fee;
}

/**
 * @param array<string, mixed>      $tariff
 * @param array<string, mixed>      $input receipts, payments, self, cash, new_ip
 * @return array<string, mixed>
 */
function krv_rko_quote( array $tariff, array $input ): array {
	$receipts = krv_rko_money( $input['receipts'] ?? 0 );
	$payments = krv_rko_money( $input['payments'] ?? 0 );
	$self     = krv_rko_money( $input['self'] ?? 0 );
	$cash     = krv_rko_money( $input['cash'] ?? 0 );
	$new_ip   = ! empty( $input['new_ip'] );
	$idle     = $receipts <= 0 && $payments <= 0 && $self <= 0 && $cash <= 0;

	$applies = true;
	$skip    = '';
	if ( ( $tariff['when'] ?? '' ) === 'new_ip_90' && ! $new_ip ) {
		$applies = false;
		$skip    = 'Только если ИП зарегистрировано не больше 90 дней.';
	}

	$monthly_fee = krv_rko_monthly( $tariff['monthly'], $receipts, $idle );
	$payment_fee = krv_rko_payments( $tariff['payments'], $payments );

	$self_fee = null;
	$cash_fee = null;
	$self_note = '';
	$cash_note = '';

	if ( ! empty( $tariff['pool'] ) && $tariff['pool'] === 'self_cash' && is_array( $tariff['side'] ?? null ) ) {
		$split    = krv_rko_pool_side( $tariff['side'], $self, $cash );
		$self_fee = $split['self'];
		$cash_fee = $split['cash'];
	} else {
		if ( is_array( $tariff['self'] ?? null ) ) {
			$self_fee = krv_rko_ruble( krv_rko_side_amount( $tariff['self'], $self ) );
		} else {
			$self_note = 'Перевод себе в открытом описании не посчитал отдельно.';
		}
		if ( is_array( $tariff['cash'] ?? null ) ) {
			$cash_fee = krv_rko_ruble( krv_rko_side_amount( $tariff['cash'], $cash ) );
		} else {
			$cash_note = 'Снятие в открытом описании этого тарифа не нашёл, в сумму не входит.';
		}
	}

	$total = $monthly_fee + $payment_fee + (int) $self_fee + (int) $cash_fee;

	return array(
		'id'          => (string) $tariff['id'],
		'bank'        => (string) $tariff['bank'],
		'name'        => (string) $tariff['name'],
		'source'      => (string) $tariff['source'],
		'sources'     => array_values( $tariff['sources'] ?? array() ),
		'checked'     => (string) ( $tariff['checked'] ?? '' ),
		'needs_review'=> ! empty( $tariff['needs_review'] ),
		'applies'     => $applies,
		'skip'        => $skip,
		'monthly'     => $monthly_fee,
		'payments'    => $payment_fee,
		'self'        => $self_fee,
		'cash'        => $cash_fee,
		'self_note'   => $self_note,
		'cash_note'   => $cash_note,
		'total'       => $applies ? $total : null,
		'notes'       => array_values( $tariff['notes'] ?? array() ),
	);
}

/**
 * @param array<string, mixed> $rule
 */
function krv_rko_side_amount( array $rule, float $amount ): float {
	$type = (string) ( $rule['type'] ?? '' );
	if ( $amount <= 0 ) {
		return 0.0;
	}
	if ( $type === 'free' ) {
		return 0.0;
	}
	if ( $type === 'free_then_percent' ) {
		$free = (float) $rule['free'];
		if ( $amount <= $free ) {
			return 0.0;
		}
		$fee = ( $amount - $free ) * (float) $rule['percent'] / 100.0;
		if ( ! empty( $rule['plus'] ) ) {
			$fee += (float) $rule['plus'];
		}
		return $fee;
	}
	if ( $type === 'step' ) {
		return krv_rko_step( $amount, (float) $rule['free'], (float) $rule['step'], (float) $rule['fee'] );
	}
	if ( $type === 'percent_band_min' ) {
		$fee = krv_rko_percent_band( $amount, $rule['bands'] );
		$min = (float) ( $rule['min'] ?? 0 );
		if ( $fee > 0 && $fee < $min ) {
			$fee = $min;
		}
		return $fee;
	}
	return 0.0;
}

/**
 * Shared free limit and marginal slices for self, then cash.
 * Plus is charged once per operation that went over the free limit.
 *
 * @param array<string, mixed> $rule
 * @return array{self: int, cash: int}
 */
function krv_rko_pool_side( array $rule, float $self, float $cash ): array {
	$free    = (float) $rule['free'];
	$plus    = (float) ( $rule['plus'] ?? 0 );
	$slices  = $rule['slices'];
	$cursor  = 0.0;
	$left_free = $free;

	$price = static function ( float $amount ) use ( &$cursor, &$left_free, $slices, $plus ): float {
		if ( $amount <= 0 ) {
			return 0.0;
		}
		$use_free = min( $amount, max( 0.0, $left_free ) );
		$left_free -= $use_free;
		$excess = $amount - $use_free;
		if ( $excess <= 0 ) {
			return 0.0;
		}
		$fee  = 0.0;
		$left = $excess;
		foreach ( $slices as $slice ) {
			if ( $left <= 0 ) {
				break;
			}
			$to   = $slice['to'];
			$room = $to === null ? $left : max( 0.0, (float) $to - $cursor );
			$take = min( $left, $room );
			if ( $take <= 0 ) {
				continue;
			}
			$fee    += $take * (float) $slice['percent'] / 100.0;
			$cursor += $take;
			$left   -= $take;
		}
		$fee += $plus;
		return $fee;
	};

	return array(
		'self' => krv_rko_ruble( $price( $self ) ),
		'cash' => krv_rko_ruble( $price( $cash ) ),
	);
}
