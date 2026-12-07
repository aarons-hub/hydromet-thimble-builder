<?php
/**
 * Engineering core: a PHP port of the data tables, normalise(), describe(), the design code,
 * drawing() and buildDXF() from assets/app.js.
 *
 * KEEP IN SYNC with assets/app.js. The server never trusts the spec, code or DXF the browser sends:
 * it rebuilds all three from the submitted configuration using this class.
 *
 * @package Hydromet_Thimble_Builder
 */

defined( 'ABSPATH' ) || exit;

final class HTB_Core {

	/** 316 stainless Sch10S pipe: DN => [OD, wall] (mm). */
	const PIPE = array(
		50  => array( 60.3, 2.77 ),
		65  => array( 73.0, 3.05 ),
		80  => array( 88.9, 3.05 ),
		100 => array( 114.3, 3.05 ),
		125 => array( 141.3, 3.40 ),
		150 => array( 168.3, 3.40 ),
		200 => array( 219.1, 3.76 ),
		250 => array( 273.1, 4.19 ),
		300 => array( 323.9, 4.57 ),
	);

	/** Flange rows: DN => [OD, PCD, bolts, bolt size, hole Ø, thickness]. */
	const FLANGES = array(
		'E' => array(
			'name'    => 'AS 2129 Table E',
			'short'   => 'Table E',
			'confirm' => array(),
			'rows'    => array(
				50  => array( 150, 114, 4, 'M16', 18, 10 ),
				65  => array( 165, 127, 4, 'M16', 18, 10 ),
				80  => array( 185, 146, 4, 'M16', 18, 10 ),
				100 => array( 215, 178, 8, 'M16', 18, 13 ),
				125 => array( 255, 210, 8, 'M16', 18, 14 ),
				150 => array( 280, 235, 8, 'M20', 22, 17 ),
				200 => array( 335, 292, 8, 'M20', 22, 19 ),
				250 => array( 405, 356, 12, 'M20', 22, 22 ),
				300 => array( 455, 406, 12, 'M24', 26, 25 ),
			),
		),
		'P' => array(
			'name'    => 'AS 4087 PN16',
			'short'   => 'PN16',
			'confirm' => array( 125 ),
			'rows'    => array(
				50  => array( 150, 114, 4, 'M16', 18, 10 ),
				65  => array( 165, 127, 4, 'M16', 18, 10 ),
				80  => array( 185, 146, 4, 'M16', 18, 10 ),
				100 => array( 215, 178, 4, 'M16', 18, 13 ),
				125 => array( 255, 210, 8, 'M16', 18, 14 ),
				150 => array( 280, 235, 8, 'M16', 18, 13 ),
				200 => array( 335, 292, 8, 'M16', 18, 19 ),
				250 => array( 405, 356, 8, 'M20', 22, 19 ),
				300 => array( 455, 406, 12, 'M20', 22, 23 ),
			),
		),
		'X' => array(
			'name'    => 'Plain end',
			'short'   => 'Plain',
			'confirm' => array(),
			'rows'    => null,
		),
	);

	/** Threaded half sockets: BSP size => [OD, height above pipe, thread major Ø] (provisional). */
	const SOCKETS = array(
		15 => array( 28, 22, 20.96 ),
		20 => array( 35, 24, 26.44 ),
		25 => array( 44, 28, 33.25 ),
		32 => array( 54, 30, 41.91 ),
		40 => array( 60, 32, 47.80 ),
		50 => array( 75, 36, 59.61 ),
	);

	const CLOCKS   = array( 12, 3, 6, 9 );
	const MAX_OT   = 4;
	const MAX_LEN  = 6000;
	const DENSITY  = 7.98e-6; // kg per mm³ (316).
	const END_CODE = array( 'E' => 'TE', 'P' => 'P16', 'X' => 'PL' );

	// ---------- JavaScript number semantics ----------

	/** Math.round(): halves round towards +∞. */
	public static function jsround( $v ) {
		return floor( $v + 0.5 );
	}

	/** Unary plus: a number, or NAN when JS would give NaN. */
	public static function num( $v ) {
		if ( is_int( $v ) || is_float( $v ) ) {
			return (float) $v;
		}
		if ( is_bool( $v ) ) {
			return $v ? 1.0 : 0.0;
		}
		if ( null === $v ) {
			return 0.0;
		}
		if ( is_string( $v ) ) {
			$t = trim( $v );
			if ( '' === $t ) {
				return 0.0;
			}
			return is_numeric( $t ) ? (float) $t : NAN;
		}
		return NAN;
	}

	/** How JS prints a number in a template string (shortest form, no trailing zeros). */
	public static function n( $v ) {
		if ( is_int( $v ) ) {
			return (string) $v;
		}
		$v = (float) $v;
		if ( floor( $v ) == $v && abs( $v ) < 1e15 ) {
			$s = sprintf( '%.0F', $v );
			return '-0' === $s ? '0' : $s;
		}
		for ( $p = 1; $p <= 15; $p++ ) {
			$s = sprintf( '%.' . $p . 'F', $v );
			if ( (float) $s === $v ) {
				return rtrim( rtrim( $s, '0' ), '.' );
			}
		}
		return (string) $v;
	}

	/**
	 * Number.prototype.toFixed(): rounds the exact binary value, ties away from zero
	 * (sprintf rounds 68.5 to "68"; JS gives "69").
	 */
	public static function fixed( $v, $d ) {
		$d             = (int) $d;
		list( $ip, $fp ) = explode( '.', sprintf( '%.53F', abs( $v ) ) );
		$digits        = $ip . substr( $fp, 0, $d );
		if ( substr( $fp, $d, 1 ) >= '5' ) {
			for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
				if ( '9' !== $digits[ $i ] ) {
					$digits[ $i ] = (string) ( (int) $digits[ $i ] + 1 );
					break;
				}
				$digits[ $i ] = '0';
			}
			if ( $i < 0 ) {
				$digits = '1' . $digits;
			}
		}
		$int = substr( $digits, 0, strlen( $digits ) - $d );
		$out = ( '' === $int ? '0' : $int ) . ( $d ? '.' . substr( $digits, -$d ) : '' );
		return ( $v < 0 ? '-' : '' ) . $out;
	}

	public static function ceil10( $v ) {
		return ceil( $v / 10 ) * 10;
	}

	// ---------- Tables ----------

	public static function sizes() {
		return array_keys( self::PIPE );
	}

	public static function flange_of( $code, $dn ) {
		if ( ! isset( self::FLANGES[ $code ] ) || null === self::FLANGES[ $code ]['rows'] ) {
			return null;
		}
		$f = self::FLANGES[ $code ];
		list( $D, $pcd, $n, $bolt, $hole, $t ) = $f['rows'][ $dn ];
		return array(
			'code'    => $code,
			'name'    => $f['name'],
			'short'   => $f['short'],
			'D'       => $D,
			'pcd'     => $pcd,
			'n'       => $n,
			'bolt'    => $bolt,
			'hole'    => $hole,
			't'       => $t,
			'confirm' => in_array( $dn, $f['confirm'], true ),
		);
	}

	public static function clock_angle( $k ) {
		$a = array(
			12 => 0,
			3  => M_PI / 2,
			6  => M_PI,
			9  => M_PI * 1.5,
		);
		return $a[ $k ];
	}

	public static function sockets_for( $dn ) {
		$out = array();
		foreach ( self::SOCKETS as $s => $row ) {
			if ( $row[0] <= self::PIPE[ $dn ][0] ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	public static function branches_for( $dn ) {
		return array_values( array_filter( self::sizes(), fn( $s ) => $s < $dn ) );
	}

	/** Geometry of one off-take: w = width along the main pipe, top = centreline-to-face height. */
	public static function ot_geom( array $o, $dn ) {
		$R = self::PIPE[ $dn ][0] / 2;
		if ( 'S' === $o['t'] ) {
			list( $sod, $sh, $thr ) = self::SOCKETS[ $o['s'] ];
			$r0 = sqrt( max( 0, $R * $R - ( $sod / 2 ) ** 2 ) );
			return array(
				'w'    => $sod,
				'r0'   => $r0,
				'top'  => $R + $sh,
				'bore' => $thr,
				'sod'  => $sod,
			);
		}
		list( $bod, $bwt ) = self::PIPE[ $o['s'] ];
		$f                 = self::flange_of( $o['f'], $o['s'] );
		$r0                = sqrt( max( 0, $R * $R - ( $bod / 2 ) ** 2 ) );
		return array(
			'w'   => $bod,
			'r0'  => $r0,
			'top' => $o['h'],
			'bod' => $bod,
			'bid' => $bod - 2 * $bwt,
			'bwt' => $bwt,
			'f'   => $f,
			'flW' => $f['D'],
		);
	}

	public static function min_length( $dn, $a, $b, array $ot = array() ) {
		$fa   = self::flange_of( $a, $dn );
		$fb   = self::flange_of( $b, $dn );
		$t    = ( $fa ? $fa['t'] : 0 ) + ( $fb ? $fb['t'] : 0 );
		$need = $t + 100;
		foreach ( $ot as $o ) {
			$need = max( $need, $t + 100 + self::ot_geom( $o, $dn )['w'] );
		}
		return (int) self::ceil10( $need );
	}

	/**
	 * Clamp any submitted configuration to a buildable one, exactly as the browser does.
	 *
	 * @param mixed $c Untrusted configuration (decoded JSON).
	 * @return array { dn, a, b, len, ot, min, note, notes }
	 */
	public static function normalise( $c ) {
		$c     = is_array( $c ) ? $c : array();
		$sizes = self::sizes();
		$dnv   = self::num( $c['dn'] ?? null );
		$dn    = ( is_finite( $dnv ) && floor( $dnv ) == $dnv && in_array( (int) $dnv, $sizes, true ) ) ? (int) $dnv : 150;
		$pick  = fn( $v ) => ( is_string( $v ) && isset( self::FLANGES[ $v ] ) ) ? $v : 'E';
		$a     = $pick( $c['a'] ?? null );
		$b     = $pick( $c['b'] ?? null );
		$notes = array();
		$is_in = fn( $v, array $list ) => is_finite( $v ) && floor( $v ) == $v && in_array( (int) $v, $list, true );

		$in_ot = ( isset( $c['ot'] ) && is_array( $c['ot'] ) && array_is_list( $c['ot'] ) ) ? array_slice( $c['ot'], 0, self::MAX_OT ) : array();
		$ot    = array();
		foreach ( $in_ot as $o ) {
			$o = is_array( $o ) ? $o : array();
			$t = ( ( $o['t'] ?? null ) === 'F' ) ? 'F' : 'S';
			$s = self::num( $o['s'] ?? null );
			if ( 'F' === $t && ! self::branches_for( $dn ) ) {
				$notes[] = 'Flanged branches need a main pipe of DN65 or larger, so this off-take is now a BSP socket.';
				$t       = 'S';
				$s       = 25.0;
			}
			if ( 'S' === $t ) {
				$ok = self::sockets_for( $dn );
				if ( ! $is_in( $s, $ok ) ) {
					$was   = $s;
					$below = array_values( array_filter( $ok, fn( $v ) => $v <= $s ) ); // NaN compares false, like JS.
					$s     = $below ? end( $below ) : $ok[0];
					if ( $is_in( $was, array_keys( self::SOCKETS ) ) ) {
						$notes[] = self::n( $was ) . " BSP is too big for DN{$dn} pipe, so {$s} BSP is used.";
					}
				}
				$s = (int) $s;
			} else {
				$ok = self::branches_for( $dn );
				if ( ! $is_in( $s, $sizes ) ) {
					$s = 50;
				}
				$s = (int) $s;
				if ( $s >= $dn ) {
					$top     = $ok[ count( $ok ) - 1 ];
					$notes[] = "A flanged branch can be at most one size below the pipe, so DN{$top} is used.";
					$s       = $top;
				}
			}
			$f    = 'F' === $t ? ( ( ( $o['f'] ?? null ) === 'P' ) ? 'P' : 'E' ) : null;
			$k    = self::num( $o['k'] ?? null );
			$k    = $is_in( $k, self::CLOCKS ) ? (int) $k : 12;
			$p    = self::num( $o['p'] ?? null );
			$h    = self::num( $o['h'] ?? null );
			$ot[] = array(
				't' => $t,
				's' => $s,
				'f' => $f,
				'k' => $k,
				'p' => (int) self::jsround( ( is_nan( $p ) || ! $p ) ? 0 : max( -1e9, min( 1e9, $p ) ) ),
				'h' => (int) self::jsround( ( is_nan( $h ) || ! $h ) ? 0 : max( -1e9, min( 1e9, $h ) ) ),
			);
		}

		$min  = self::min_length( $dn, $a, $b, $ot );
		$lv   = self::num( $c['len'] ?? null );
		$len  = (int) self::jsround( ( is_nan( $lv ) || ! $lv ) ? 600 : max( -1e9, min( 1e9, $lv ) ) );
		$note = $len < $min ? "Minimum length for this size, flanges and off-takes is {$min} mm." :
			( $len > self::MAX_LEN ? 'Maximum length is ' . self::MAX_LEN . ' mm (one pipe length).' : '' );
		$len  = min( self::MAX_LEN, max( $min, $len ) );

		$fa = self::flange_of( $a, $dn );
		$fb = self::flange_of( $b, $dn );
		$tA = $fa ? $fa['t'] : 0;
		$tB = $fb ? $fb['t'] : 0;
		$R  = self::PIPE[ $dn ][0] / 2;

		foreach ( $ot as $i => &$o ) {
			$g    = self::ot_geom( $o, $dn );
			$pmin = (int) ceil( $tA + 50 + $g['w'] / 2 );
			$pmax = (int) floor( $len - $tB - 50 - $g['w'] / 2 );
			if ( ! $o['p'] ) {
				$o['p'] = (int) self::ceil10( $len / 2 );
			}
			if ( $o['p'] < $pmin || $o['p'] > $pmax ) {
				$notes[] = 'Off-take ' . ( $i + 1 ) . ": position must be between {$pmin} and {$pmax} mm from End A.";
				$o['p']  = min( $pmax, max( $pmin, $o['p'] ) );
			}
			if ( 'F' === $o['t'] ) {
				$bf   = self::flange_of( $o['f'], $o['s'] );
				$hmin = self::ceil10( $R + $bf['t'] + 50 );
				// The branch flange must clear the main end flanges.
				foreach ( array( array( $fa, $tA / 2 ), array( $fb, $len - $tB / 2 ) ) as list( $mf, $xm ) ) {
					if ( $mf && abs( $o['p'] - $xm ) < $bf['D'] / 2 + $mf['t'] / 2 + 10 ) {
						$hmin = max( $hmin, self::ceil10( $mf['D'] / 2 + $bf['t'] + 10 ) );
					}
				}
				$hmin = (int) $hmin;
				if ( ! $o['h'] ) {
					$o['h'] = (int) max( $hmin, self::ceil10( $R + 150 ) );
				}
				if ( $o['h'] < $hmin ) {
					$notes[] = 'Off-take ' . ( $i + 1 ) . ": height must be at least {$hmin} mm so the branch flange clears.";
					$o['h']  = $hmin;
				}
				if ( $o['h'] > 1500 ) {
					$notes[] = 'Off-take ' . ( $i + 1 ) . ': maximum height is 1500 mm.';
					$o['h']  = 1500;
				}
			} else {
				$o['h'] = 0;
			}
		}
		unset( $o );

		// Off-takes at the same clock position must not overlap.
		$cnt = count( $ot );
		for ( $i = 0; $i < $cnt; $i++ ) {
			for ( $j = $i + 1; $j < $cnt; $j++ ) {
				$o = $ot[ $i ];
				$q = $ot[ $j ];
				if ( $o['k'] !== $q['k'] ) {
					continue;
				}
				$go = self::ot_geom( $o, $dn );
				$gq = self::ot_geom( $q, $dn );
				$wo = 'F' === $o['t'] ? $go['flW'] : $go['w'];
				$wq = 'F' === $q['t'] ? $gq['flW'] : $gq['w'];
				if ( abs( $o['p'] - $q['p'] ) < ( $wo + $wq ) / 2 + 20 ) {
					$notes[] = 'Off-takes ' . ( $i + 1 ) . ' and ' . ( $j + 1 ) . ' overlap. Move one along the pipe or to another clock position.';
				}
			}
		}

		$check = array( $fa, $fb );
		foreach ( $ot as $o ) {
			if ( 'F' === $o['t'] ) {
				$check[] = self::flange_of( $o['f'], $o['s'] );
			}
		}
		foreach ( $check as $f ) {
			if ( $f && $f['confirm'] ) {
				$notes[] = 'AS 4087 PN16 DN125 flange thickness is to be confirmed by Hydromet when quoting.';
				break;
			}
		}

		return array(
			'dn'    => $dn,
			'a'     => $a,
			'b'     => $b,
			'len'   => (int) $len,
			'ot'    => $ot,
			'min'   => $min,
			'note'  => $note,
			'notes' => $notes,
		);
	}

	/** The plain configuration (dn, a, b, len, ot) out of a normalise() result. */
	public static function config( array $n ) {
		return array(
			'dn'  => $n['dn'],
			'a'   => $n['a'],
			'b'   => $n['b'],
			'len' => $n['len'],
			'ot'  => $n['ot'],
		);
	}

	public static function describe( array $c ) {
		list( $od, $wt ) = self::PIPE[ $c['dn'] ];
		$fa              = self::flange_of( $c['a'], $c['dn'] );
		$fb              = self::flange_of( $c['b'], $c['dn'] );
		$id              = $od - 2 * $wt;
		$ring            = fn( $D, $d, $l ) => M_PI / 4 * ( $D * $D - $d * $d ) * $l * self::DENSITY;
		$fm              = fn( $f, $bore ) => $f ? ( M_PI / 4 * ( $f['D'] * $f['D'] - $bore * $bore ) - $f['n'] * M_PI / 4 * $f['hole'] * $f['hole'] ) * $f['t'] * self::DENSITY : 0;
		$ot              = array();
		$ot_mass         = 0;
		foreach ( $c['ot'] ?? array() as $o ) {
			$o['g'] = self::ot_geom( $o, $c['dn'] );
			$g      = $o['g'];
			$ot[]   = $o;
			$ot_mass += 'S' === $o['t']
				? $ring( $g['sod'], $g['bore'], self::SOCKETS[ $o['s'] ][1] + $od / 2 - $g['r0'] )
				: $ring( $g['bod'], $g['bid'], $o['h'] - $g['f']['t'] - $g['r0'] ) + $fm( $g['f'], $g['bod'] );
		}
		return array(
			'od'   => $od,
			'wt'   => $wt,
			'id'   => $id,
			'fa'   => $fa,
			'fb'   => $fb,
			'ot'   => $ot,
			'mass' => $ring( $od, $id, $c['len'] ) + $fm( $fa, $od ) + $fm( $fb, $od ) + $ot_mass,
			'code' => self::code_of( $c ),
			'base' => self::base_code( $c ),
		);
	}

	// ---------- Codes and text ----------

	public static function base_code( array $c ) {
		return 'SXTHIMBLE' . $c['dn'] . 'X' . $c['len'] . self::END_CODE[ $c['a'] ] . '-' . self::END_CODE[ $c['b'] ];
	}

	public static function ot_code( array $o ) {
		return 'S' === $o['t']
			? "S{$o['s']}P{$o['p']}C{$o['k']}"
			: "F{$o['s']}" . self::END_CODE[ $o['f'] ] . "P{$o['p']}C{$o['k']}H{$o['h']}";
	}

	public static function code_of( array $c ) {
		return implode( '-', array_merge( array( self::base_code( $c ) ), array_map( array( __CLASS__, 'ot_code' ), $c['ot'] ?? array() ) ) );
	}

	public static function end_text( $f ) {
		return $f
			? "{$f['name']} slip-on, {$f['n']} × Ø{$f['hole']} holes ({$f['bolt']}) on {$f['pcd']} PCD, {$f['t']} thk" . ( $f['confirm'] ? ' (thickness to be confirmed)' : '' )
			: 'Plain end, square cut';
	}

	public static function ot_text( array $o ) {
		if ( 'S' === $o['t'] ) {
			return "{$o['s']} BSP threaded socket, {$o['p']} mm from End A, {$o['k']} o'clock";
		}
		return "DN{$o['s']} flanged branch, " . self::FLANGES[ $o['f'] ]['name'] . ", {$o['p']} mm from End A, {$o['k']} o'clock, {$o['h']} mm centre to face"
			. ( self::flange_of( $o['f'], $o['s'] )['confirm'] ? ' (flange thickness to be confirmed)' : '' );
	}

	// ---------- DXF ----------

	/** Math.round(v * 1e4) / 1e4, printed the way JS prints it. */
	private static function f4( $v ) {
		$n   = (int) self::jsround( $v * 1e4 );
		$abs = abs( $n );
		$ip  = intdiv( $abs, 10000 );
		$fp  = $abs % 10000;
		$s   = (string) $ip . ( $fp ? '.' . rtrim( str_pad( (string) $fp, 4, '0', STR_PAD_LEFT ), '0' ) : '' );
		return ( $n < 0 ? '-' : '' ) . $s;
	}

	public static function build_dxf( array $c, $date_str ) {
		$dw                         = HTB_Drawing::make( $c, $date_str );
		list( $bx0, $y0, $bx1, $by1 ) = $dw['box'];
		$out                        = array();
		$g                          = function ( $code, $v ) use ( &$out ) {
			$out[] = (string) $code;
			$out[] = is_float( $v ) ? self::n( $v ) : (string) $v;
		};
		$g( 0, 'SECTION' );
		$g( 2, 'HEADER' );
		$g( 9, '$ACADVER' );
		$g( 1, 'AC1009' );
		$g( 9, '$INSUNITS' );
		$g( 70, 4 );
		$g( 9, '$LTSCALE' );
		$g( 40, self::f4( max( 1, $dw['th'] / 2.5 ) ) );
		$g( 9, '$EXTMIN' );
		$g( 10, self::f4( $bx0 ) );
		$g( 20, self::f4( $y0 ) );
		$g( 30, 0 );
		$g( 9, '$EXTMAX' );
		$g( 10, self::f4( $bx1 ) );
		$g( 20, self::f4( $by1 ) );
		$g( 30, 0 );
		$g( 0, 'ENDSEC' );
		$g( 0, 'SECTION' );
		$g( 2, 'TABLES' );
		$ltypes = array(
			array( 'CONTINUOUS', 'Solid line', array() ),
			array( 'DASHED', '__ __ __', array( 6, -3 ) ),
			array( 'CENTER', '____ _ ____', array( 12, -3, 3, -3 ) ),
		);
		$g( 0, 'TABLE' );
		$g( 2, 'LTYPE' );
		$g( 70, count( $ltypes ) );
		foreach ( $ltypes as list( $n, $desc, $pat ) ) {
			$g( 0, 'LTYPE' );
			$g( 2, $n );
			$g( 70, 0 );
			$g( 3, $desc );
			$g( 72, 65 );
			$g( 73, count( $pat ) );
			$g( 40, self::f4( array_sum( array_map( 'abs', $pat ) ) ) );
			foreach ( $pat as $v ) {
				$g( 49, self::f4( $v ) );
			}
		}
		$g( 0, 'ENDTAB' );
		$layers = array( array( 'OUTLINE', 7, 'CONTINUOUS' ), array( 'HIDDEN', 8, 'DASHED' ), array( 'CENTRE', 1, 'CENTER' ), array( 'DIM', 3, 'CONTINUOUS' ), array( 'TEXT', 7, 'CONTINUOUS' ), array( 'BORDER', 5, 'CONTINUOUS' ) );
		$g( 0, 'TABLE' );
		$g( 2, 'LAYER' );
		$g( 70, count( $layers ) );
		foreach ( $layers as list( $n, $col, $lt ) ) {
			$g( 0, 'LAYER' );
			$g( 2, $n );
			$g( 70, 0 );
			$g( 62, $col );
			$g( 6, $lt );
		}
		$g( 0, 'ENDTAB' );
		$g( 0, 'TABLE' );
		$g( 2, 'STYLE' );
		$g( 70, 1 );
		$g( 0, 'STYLE' );
		$g( 2, 'STANDARD' );
		$g( 70, 0 );
		$g( 40, 0 );
		$g( 41, 1 );
		$g( 50, 0 );
		$g( 71, 0 );
		$g( 42, 2.5 );
		$g( 3, 'txt' );
		$g( 4, '' );
		$g( 0, 'ENDTAB' );
		$g( 0, 'ENDSEC' );
		$g( 0, 'SECTION' );
		$g( 2, 'ENTITIES' );
		$clean = fn( $s ) => preg_replace( '/[^\x20-\x7E]/', '', str_replace( array( 'Ø', '×', '—' ), array( '%%c', 'x', '-' ), $s ) );
		foreach ( $dw['ents'] as $e ) {
			$type  = $e[0];
			$layer = $e[1];
			if ( 'LINE' === $type ) {
				$g( 0, 'LINE' );
				$g( 8, $layer );
				$g( 10, self::f4( $e[2] ) );
				$g( 20, self::f4( $e[3] ) );
				$g( 30, 0 );
				$g( 11, self::f4( $e[4] ) );
				$g( 21, self::f4( $e[5] ) );
				$g( 31, 0 );
			} elseif ( 'CIRCLE' === $type ) {
				$g( 0, 'CIRCLE' );
				$g( 8, $layer );
				$g( 10, self::f4( $e[2] ) );
				$g( 20, self::f4( $e[3] ) );
				$g( 30, 0 );
				$g( 40, self::f4( $e[4] ) );
			} elseif ( 'POLY' === $type ) {
				$g( 0, 'POLYLINE' );
				$g( 8, $layer );
				$g( 66, 1 );
				$g( 10, 0 );
				$g( 20, 0 );
				$g( 30, 0 );
				$g( 70, $e[3] ? 1 : 0 );
				foreach ( $e[2] as $p ) {
					$g( 0, 'VERTEX' );
					$g( 8, $layer );
					$g( 10, self::f4( $p[0] ) );
					$g( 20, self::f4( $p[1] ) );
					$g( 30, 0 );
				}
				$g( 0, 'SEQEND' );
				$g( 8, $layer );
			} elseif ( 'TEXT' === $type ) {
				list( , , $x, $y, $h, $s, $al, $rot ) = $e;
				$g( 0, 'TEXT' );
				$g( 8, $layer );
				$g( 10, self::f4( $x ) );
				$g( 20, self::f4( $y ) );
				$g( 30, 0 );
				$g( 40, self::f4( $h ) );
				$g( 1, $clean( $s ) );
				if ( $rot ) {
					$g( 50, $rot );
				}
				if ( 'L' !== $al ) {
					$g( 72, 'C' === $al ? 1 : 2 );
					$g( 11, self::f4( $x ) );
					$g( 21, self::f4( $y ) );
					$g( 31, 0 );
				}
			}
		}
		$g( 0, 'ENDSEC' );
		$g( 0, 'EOF' );
		return implode( "\r\n", $out ) . "\r\n";
	}
}
