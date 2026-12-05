<?php
/**
 * CLI: php tests/rko-quote-test.php
 * Prints the five acceptance cases and checks PHP against the JS port.
 */

require __DIR__ . '/../includes/tools/quote.php';
require __DIR__ . '/../includes/tools/tariffs.php';
require __DIR__ . '/../includes/tools/guard.php';

$bundle = krv_rko_default_bundle();
$cases  = array(
	'zero'    => array( 'receipts' => 0, 'payments' => 0, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
	'40k5'    => array( 'receipts' => 40000, 'payments' => 5, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
	'49999'   => array( 'receipts' => 49999, 'payments' => 0, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
	'50000'   => array( 'receipts' => 50000, 'payments' => 0, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
	'300k30'  => array( 'receipts' => 300000, 'payments' => 30, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
	'1m100'   => array( 'receipts' => 1000000, 'payments' => 100, 'self' => 0, 'cash' => 0, 'new_ip' => false ),
);

$expect = array(
	'sber-prime-min' => array(
		'zero' => 490, '40k5' => 490, '49999' => 490, '50000' => 0, '300k30' => 3225, '1m100' => 12255,
	),
	'alfa-percent' => array(
		'zero' => 0, '40k5' => 400, '49999' => 500, '50000' => 500, '300k30' => 3000, '1m100' => 22500,
	),
	'tbank-simple' => array(
		'zero' => 0, '40k5' => 735, '49999' => 490, '50000' => 490, '300k30' => 1960, '1m100' => 5390,
	),
	'vtb-percent' => array(
		'zero' => 0, '40k5' => 400, '49999' => 500, '50000' => 500, '300k30' => 3000, '1m100' => 10000,
	),
);

$failed = 0;
$dump   = array();
foreach ( $bundle['tariffs'] as $tariff ) {
	foreach ( $cases as $name => $input ) {
		$q = krv_rko_quote( $tariff, $input );
		$dump[ $tariff['id'] ][ $name ] = $q['total'];
		if ( isset( $expect[ $tariff['id'] ][ $name ] ) && $q['total'] !== $expect[ $tariff['id'] ][ $name ] ) {
			fwrite( STDERR, "FAIL {$tariff['id']} {$name} got {$q['total']} want {$expect[$tariff['id']][$name]}\n" );
			$failed++;
		}
		if ( $q['source'] === '' ) {
			fwrite( STDERR, "FAIL {$tariff['id']} has no source\n" );
			$failed++;
		}
	}
}

$own = array( '45.84.226.202' );
$resolve_public = static function () {
	return array( '45.84.226.202' );
};
$resolve_private = static function () {
	return array( '127.0.0.1' );
};
$checks = array(
	array( '127.0.0.1', false ),
	array( '10.1.1.1', false ),
	array( '172.16.0.5', false ),
	array( '192.168.1.9', false ),
	array( '169.254.169.254', false ),
	array( 'localhost', false ),
	array( '45.84.226.202', false ),
	array( '2130706433', false ),
	array( 'krivoshein.site', true, $resolve_public ),
	array( 'evil.example', false, $resolve_private ),
);
foreach ( $checks as $row ) {
	$host = $row[0];
	$ok   = $row[1];
	$res  = $row[2] ?? null;
	$got  = krv_tools_assess_host( $host, $own, $res );
	if ( $got['ok'] !== $ok ) {
		fwrite( STDERR, "FAIL guard {$host} ok=" . ( $got['ok'] ? '1' : '0' ) . " {$got['error']}\n" );
		$failed++;
	}
}

$js = tempnam( sys_get_temp_dir(), 'rko' );
$script = 'const calc = require(' . json_encode( dirname( __DIR__ ) . '/assets/js/rko-calc.js' ) . ");\n"
	. 'const bundle = ' . json_encode( $bundle, JSON_UNESCAPED_UNICODE ) . ";\n"
	. 'const cases = ' . json_encode( $cases ) . ";\n"
	. "const out = {};\n"
	. "for (const t of bundle.tariffs) { out[t.id] = {}; for (const [name, input] of Object.entries(cases)) { out[t.id][name] = calc.quote(t, input).total; } }\n"
	. "process.stdout.write(JSON.stringify(out));\n";
file_put_contents( $js, $script );
$node = shell_exec( 'node ' . escapeshellarg( $js ) . ' 2>/tmp/rko-js.err' );
unlink( $js );
$js_out = json_decode( (string) $node, true );
if ( ! is_array( $js_out ) ) {
	fwrite( STDERR, "FAIL node did not return JSON\n" );
	fwrite( STDERR, (string) file_get_contents( '/tmp/rko-js.err' ) );
	$failed++;
} else {
	foreach ( $dump as $id => $row ) {
		foreach ( $row as $name => $total ) {
			if ( ! is_array( $js_out[ $id ] ?? null ) || ! array_key_exists( $name, $js_out[ $id ] ) ) {
				fwrite( STDERR, "FAIL js {$id} {$name} missing\n" );
				$failed++;
				continue;
			}
			$js_total = $js_out[ $id ][ $name ];
			$same     = ( $total === null && $js_total === null ) || (int) $js_total === (int) $total;
			if ( ! $same ) {
				fwrite( STDERR, "FAIL js {$id} {$name} php {$total} js {$js_total}\n" );
				$failed++;
			}
		}
	}
}

if ( $failed > 0 ) {
	fwrite( STDERR, "{$failed} failed\n" );
	exit( 1 );
}

echo "ok\n";
foreach ( array( 'sber-prime-min', 'alfa-percent', 'alfa-under-1m', 'alfa-fast', 'tbank-simple', 'tbank-advanced', 'tochka-start', 'vtb-percent' ) as $id ) {
	echo $id;
	foreach ( $cases as $name => $_input ) {
		echo " {$name}=" . $dump[ $id ][ $name ];
	}
	echo "\n";
}
