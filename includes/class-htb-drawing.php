<?php
/**
 * PHP port of drawing() from assets/app.js: front, end and isometric views plus the title block,
 * as a flat list of LINE / CIRCLE / POLY / TEXT entities. KEEP IN SYNC with assets/app.js.
 *
 * @package Hydromet_Thimble_Builder
 */

defined( 'ABSPATH' ) || exit;

final class HTB_Drawing {

	const N = 96; // Segments per circle in the isometric view.

	private $ents = array();
	private $bb   = array( INF, INF, -INF, -INF );
	private $th   = 5;

	/** @return array { ents, box: [x0, y0, x1, y1], th } */
	public static function make( array $c, $date_str ) {
		$dw = new self();
		return $dw->draw( $c, (string) $date_str );
	}

	// ---------- primitives ----------

	private function grow( $x, $y ) {
		$this->bb = array( min( $this->bb[0], $x ), min( $this->bb[1], $y ), max( $this->bb[2], $x ), max( $this->bb[3], $y ) );
	}

	private function line( $x1, $y1, $x2, $y2, $layer = 'OUTLINE' ) {
		$this->ents[] = array( 'LINE', $layer, $x1, $y1, $x2, $y2 );
		$this->grow( $x1, $y1 );
		$this->grow( $x2, $y2 );
	}

	private function circle( $x, $y, $rad, $layer = 'OUTLINE' ) {
		$this->ents[] = array( 'CIRCLE', $layer, $x, $y, $rad );
		$this->grow( $x - $rad, $y - $rad );
		$this->grow( $x + $rad, $y + $rad );
	}

	private function poly( array $pts, $closed, $layer = 'OUTLINE' ) {
		if ( count( $pts ) < 2 ) {
			return;
		}
		$this->ents[] = array( 'POLY', $layer, $pts, $closed );
		foreach ( $pts as $p ) {
			$this->grow( $p[0], $p[1] );
		}
	}

	private static function slen( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : preg_match_all( '/./us', $s );
	}

	private function text( $x, $y, $h, $s, $align = 'L', $layer = 'TEXT', $rot = 0 ) {
		$this->ents[] = array( 'TEXT', $layer, $x, $y, $h, $s, $align, $rot );
		$w            = self::slen( $s ) * $h * 0.75;
		if ( $rot ) {
			$this->grow( $x - $h * 1.2, $y - $w / 2 );
			$this->grow( $x + $h * 0.2, $y + $w / 2 );
			return;
		}
		$x0 = 'C' === $align ? $x - $w / 2 : ( 'R' === $align ? $x - $w : $x );
		$this->grow( $x0, $y );
		$this->grow( $x0 + $w, $y + $h );
	}

	private function rect( $x1, $y1, $x2, $y2, $layer = 'OUTLINE' ) {
		$this->poly( array( array( $x1, $y1 ), array( $x2, $y1 ), array( $x2, $y2 ), array( $x1, $y2 ) ), true, $layer );
	}

	private function arrow( $x, $y, $ang ) {
		$a = $this->th * 0.9;
		$s = 0.3;
		$this->line( $x, $y, $x + $a * cos( $ang + $s ), $y + $a * sin( $ang + $s ), 'DIM' );
		$this->line( $x, $y, $x + $a * cos( $ang - $s ), $y + $a * sin( $ang - $s ), 'DIM' );
	}

	private static function sign( $v ) {
		return $v > 0 ? 1 : ( $v < 0 ? -1 : 0 );
	}

	private function hdim( $x1, $x2, $y_ref, $y_dim, $label ) {
		$th = $this->th;
		$o  = self::sign( $y_dim - $y_ref ) * $th * 0.6;
		$this->line( $x1, $y_ref + $o * 0.3, $x1, $y_dim + $o, 'DIM' );
		$this->line( $x2, $y_ref + $o * 0.3, $x2, $y_dim + $o, 'DIM' );
		$this->line( $x1, $y_dim, $x2, $y_dim, 'DIM' );
		$this->arrow( $x1, $y_dim, 0 );
		$this->arrow( $x2, $y_dim, M_PI );
		$this->text( ( $x1 + $x2 ) / 2, $y_dim + $th * 0.5, $th, $label, 'C', 'DIM' );
	}

	private function vdim( $y1, $y2, $x_ref, $x_dim, $label ) {
		$th = $this->th;
		$o  = self::sign( $x_dim - $x_ref ) * $th * 0.6;
		$this->line( $x_ref + $o * 0.3, $y1, $x_dim + $o, $y1, 'DIM' );
		$this->line( $x_ref + $o * 0.3, $y2, $x_dim + $o, $y2, 'DIM' );
		$this->line( $x_dim, $y1, $x_dim, $y2, 'DIM' );
		$this->arrow( $x_dim, $y1, M_PI / 2 );
		$this->arrow( $x_dim, $y2, -M_PI / 2 );
		$this->text( $x_dim - $th * 0.4, ( $y1 + $y2 ) / 2, $th, $label, 'C', 'DIM', 90 );
	}

	private static function hole_angles( array $f ) {
		$out = array();
		for ( $i = 0; $i < $f['n']; $i++ ) {
			$out[] = M_PI / $f['n'] + 2 * M_PI * $i / $f['n'];
		}
		return $out;
	}

	/** Distinct hole offsets (cos side) to 3 dp, as the JS Set of toFixed(3) strings. */
	private static function hole_offsets( array $f ) {
		$s = array();
		foreach ( self::hole_angles( $f ) as $t ) {
			$s[] = sprintf( '%.3F', $f['pcd'] / 2 * cos( $t ) );
		}
		return array_map( 'floatval', array_values( array_unique( $s ) ) );
	}

	/** Split a segment where it crosses a circle: [[x1, y1, x2, y2, inside], ...]. */
	private static function split_circle( $x1, $y1, $x2, $y2, $cx, $cy, $rc ) {
		$dx   = $x2 - $x1;
		$dy   = $y2 - $y1;
		$fx   = $x1 - $cx;
		$fy   = $y1 - $cy;
		$A    = $dx * $dx + $dy * $dy;
		$B    = 2 * ( $fx * $dx + $fy * $dy );
		$C    = $fx * $fx + $fy * $fy - $rc * $rc;
		$disc = $B * $B - 4 * $A * $C;
		$ts   = array( 0, 1 );
		if ( $A > 0 && $disc > 0 ) {
			$s = sqrt( $disc );
			foreach ( array( ( -$B - $s ) / ( 2 * $A ), ( -$B + $s ) / ( 2 * $A ) ) as $t ) {
				if ( $t > 1e-6 && $t < 1 - 1e-6 ) {
					$ts[] = $t;
				}
			}
		}
		usort( $ts, fn( $p, $q ) => $p <=> $q );
		$out = array();
		for ( $i = 0; $i < count( $ts ) - 1; $i++ ) {
			$tm    = ( $ts[ $i ] + $ts[ $i + 1 ] ) / 2;
			$mx    = $x1 + $dx * $tm - $cx;
			$my    = $y1 + $dy * $tm - $cy;
			$out[] = array( $x1 + $dx * $ts[ $i ], $y1 + $dy * $ts[ $i ], $x1 + $dx * $ts[ $i + 1 ], $y1 + $dy * $ts[ $i + 1 ], $mx * $mx + $my * $my < $rc * $rc );
		}
		return $out;
	}

	/** Draw [x1, x2] at y minus the gap intervals. */
	private function gap_line( $x1, $x2, $y, array $gaps, $layer = 'OUTLINE' ) {
		$segs = array( array( $x1, $x2 ) );
		foreach ( $gaps as list( $g1, $g2 ) ) {
			$next = array();
			foreach ( $segs as list( $a, $b ) ) {
				$o = array();
				if ( $g1 > $a ) {
					$o[] = array( $a, min( $b, $g1 ) );
				}
				if ( $g2 < $b ) {
					$o[] = array( max( $a, $g2 ), $b );
				}
				foreach ( $o as $pq ) {
					if ( $pq[1] - $pq[0] > 0.01 ) {
						$next[] = $pq;
					}
				}
			}
			$segs = $next;
		}
		foreach ( $segs as list( $a, $b ) ) {
			$this->line( $a, $y, $b, $y, $layer );
		}
	}

	// ---------- isometric helpers ----------

	private static function iso_p( array $v ) {
		return array( ( $v[0] - $v[2] ) / M_SQRT2, ( 2 * $v[1] - $v[0] - $v[2] ) / sqrt( 6 ) );
	}

	private static function view() {
		$k = 1 / sqrt( 3 );
		return array( $k, $k, $k );
	}

	private static function dot( array $a, array $b ) {
		return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
	}

	private static function add( array $a, array $b, $k = 1 ) {
		return array( $a[0] + $b[0] * $k, $a[1] + $b[1] * $k, $a[2] + $b[2] * $k );
	}

	private static function basis( array $u ) {
		return abs( $u[0] ) > 0.9 ? array( array( 0, 1, 0 ), array( 0, 0, 1 ) ) : array( array( 1, 0, 0 ), array( 0, $u[2], -$u[1] ) );
	}

	private static function circ3( array $c0, array $u, $rad, array $off = array( 0, 0 ) ) {
		list( $e1, $e2 ) = self::basis( $u );
		$cc              = self::add( self::add( $c0, $e1, $off[0] ), $e2, $off[1] );
		$out             = array();
		for ( $i = 0; $i < self::N; $i++ ) {
			$t     = 2 * M_PI * $i / self::N;
			$out[] = self::iso_p( self::add( self::add( $cc, $e1, $rad * cos( $t ) ), $e2, $rad * sin( $t ) ) );
		}
		return $out;
	}

	/** Monotone-chain convex hull, CCW; each point keeps its source index in [2]. */
	private static function hull( array $pts ) {
		$p = array();
		foreach ( $pts as $i => $q ) {
			$p[] = array( $q[0], $q[1], $i );
		}
		usort( $p, fn( $a, $b ) => ( $a[0] <=> $b[0] ) ?: ( $a[1] <=> $b[1] ) );
		$cr = fn( $o, $a, $b ) => ( $a[0] - $o[0] ) * ( $b[1] - $o[1] ) - ( $a[1] - $o[1] ) * ( $b[0] - $o[0] );
		$lo = array();
		$up = array();
		foreach ( $p as $q ) {
			while ( count( $lo ) > 1 && $cr( $lo[ count( $lo ) - 2 ], $lo[ count( $lo ) - 1 ], $q ) <= 0 ) {
				array_pop( $lo );
			}
			$lo[] = $q;
		}
		foreach ( array_reverse( $p ) as $q ) {
			while ( count( $up ) > 1 && $cr( $up[ count( $up ) - 2 ], $up[ count( $up ) - 1 ], $q ) <= 0 ) {
				array_pop( $up );
			}
			$up[] = $q;
		}
		return array_merge( array_slice( $lo, 0, -1 ), array_slice( $up, 0, -1 ) );
	}

	/** A cylinder from c0 to c1; $feats(face centre, u) returns extra circles drawn on the visible end face. */
	private static function cyl( array $c0, array $c1, $rad, $feats, array $face_ok = array( true, true ) ) {
		$u0      = array( $c1[0] - $c0[0], $c1[1] - $c0[1], $c1[2] - $c0[2] );
		$len     = sqrt( $u0[0] * $u0[0] + $u0[1] * $u0[1] + $u0[2] * $u0[2] );
		$u       = array( $u0[0] / $len, $u0[1] / $len, $u0[2] / $len );
		$vis_end = self::dot( $u, self::view() ) > 1e-9 ? 1 : 0;
		$vis     = $vis_end ? $c1 : $c0;
		$oth     = $vis_end ? $c0 : $c1;
		$vis_e   = self::circ3( $vis, $u, $rad );
		$oth_e   = self::circ3( $oth, $u, $rad );
		$h       = self::hull( array_merge( $oth_e, $vis_e ) );
		$on_hull = array();
		foreach ( $h as $q ) {
			if ( $q[2] >= self::N ) {
				$on_hull[ $q[2] - self::N ] = true;
			}
		}
		return array(
			'h'        => $h,
			'visE'     => $vis_e,
			'onHull'   => $on_hull,
			'feats'    => ( $face_ok[ $vis_end ] && $feats ) ? $feats( $vis, $u ) : array(),
			'drawFace' => $face_ok[ $vis_end ],
			'depth'    => self::dot( array( ( $c0[0] + $c1[0] ) / 2, ( $c0[1] + $c1[1] ) / 2, ( $c0[2] + $c1[2] ) / 2 ), self::view() ),
		);
	}

	private static function flange_feats( array $f, $bore_r, $pipe_r ) {
		return function ( $cc, $u ) use ( $f, $bore_r, $pipe_r ) {
			$out = array( self::circ3( $cc, $u, $pipe_r ) );
			if ( $bore_r ) {
				$out[] = self::circ3( $cc, $u, $bore_r );
			}
			foreach ( self::hole_angles( $f ) as $t ) {
				$out[] = self::circ3( $cc, $u, $f['hole'] / 2, array( $f['pcd'] / 2 * cos( $t ), $f['pcd'] / 2 * sin( $t ) ) );
			}
			return $out;
		};
	}

	/** Cyrus–Beck: [tE, tL] of the segment inside a CCW convex polygon, or null. */
	private static function inside_interval( array $a, array $b, array $poly ) {
		$te = 0;
		$tl = 1;
		$n  = count( $poly );
		for ( $i = 0; $i < $n; $i++ ) {
			$p0  = $poly[ $i ];
			$p1  = $poly[ ( $i + 1 ) % $n ];
			$nx  = $p1[1] - $p0[1];
			$ny  = -( $p1[0] - $p0[0] );
			$num = $nx * ( $a[0] - $p0[0] ) + $ny * ( $a[1] - $p0[1] );
			$den = $nx * ( $b[0] - $a[0] ) + $ny * ( $b[1] - $a[1] );
			if ( abs( $den ) < 1e-12 ) {
				if ( $num > -1e-9 ) {
					return null;
				}
				continue;
			}
			$t = -$num / $den;
			if ( $den < 0 ) {
				$te = max( $te, $t );
			} else {
				$tl = min( $tl, $t );
			}
			if ( $te >= $tl ) {
				return null;
			}
		}
		return array( $te, $tl );
	}

	private static function add_visible( array &$iso, array $a, array $b, array $occluders, $layer = 'OUTLINE' ) {
		$vis = array( array( 0, 1 ) );
		foreach ( $occluders as $o ) {
			$iv = self::inside_interval( $a, $b, $o );
			if ( ! $iv ) {
				continue;
			}
			$next = array();
			foreach ( $vis as list( $s, $e ) ) {
				if ( $iv[0] > $s && min( $e, $iv[0] ) - $s > 1e-6 ) {
					$next[] = array( $s, min( $e, $iv[0] ) );
				}
				if ( $iv[1] < $e && $e - max( $s, $iv[1] ) > 1e-6 ) {
					$next[] = array( max( $s, $iv[1] ), $e );
				}
			}
			$vis = $next;
			if ( ! $vis ) {
				return;
			}
		}
		foreach ( $vis as list( $s, $e ) ) {
			$iso[] = array( $a[0] + ( $b[0] - $a[0] ) * $s, $a[1] + ( $b[1] - $a[1] ) * $s, $a[0] + ( $b[0] - $a[0] ) * $e, $a[1] + ( $b[1] - $a[1] ) * $e, $layer );
		}
	}

	private static function iso_ring( array &$iso, array $pts, array $occ, $skip = null ) {
		$n = count( $pts );
		foreach ( $pts as $i => $p ) {
			$j = ( $i + 1 ) % $n;
			if ( $skip && isset( $skip[ $i ] ) && isset( $skip[ $j ] ) ) {
				continue;
			}
			self::add_visible( $iso, $p, $pts[ $j ], $occ );
		}
	}

	// ---------- the drawing ----------

	private function draw( array $c, $date_str ) {
		$d    = HTB_Core::describe( $c );
		$od   = $d['od'];
		$id   = $d['id'];
		$fa   = $d['fa'];
		$fb   = $d['fb'];
		$L    = $c['len'];
		$OT   = $d['ot'];
		$R    = $od / 2;
		$r    = $id / 2;
		$Dmax = max( $od, $fa ? $fa['D'] : 0, $fb ? $fb['D'] : 0 );

		$reach = function ( $k ) use ( $OT ) {
			$m = 0;
			foreach ( $OT as $o ) {
				if ( $o['k'] === $k ) {
					$m = max( $m, $o['g']['top'] );
				}
			}
			return $m;
		};

		$upX      = max( $Dmax / 2, $reach( 12 ) );
		$dnX      = max( $Dmax / 2, $reach( 6 ) );
		$extent_w = $L + 2.4 * max( $Dmax, $reach( 3 ) * 2, $reach( 9 ) * 2 );
		$th       = max( 5, HTB_Core::jsround( $extent_w / 140 ) );
		$this->th = $th;
		$gap      = max( $Dmax * 0.6, $th * 7 );
		$upper    = fn( $s ) => function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $s, 'UTF-8' ) : strtoupper( $s );

		// ---- FRONT VIEW: axis along X, y up, z towards the viewer (3 o'clock), centred on y = 0.
		$tA       = $fa ? $fa['t'] : 0;
		$tB       = $fb ? $fb['t'] : 0;
		$gaps_top = array();
		$gaps_bot = array();
		foreach ( $OT as $o ) {
			$hw = $o['g']['w'] / 2;
			if ( 12 === $o['k'] ) {
				$gaps_top[] = array( $o['p'] - $hw, $o['p'] + $hw );
			}
			if ( 6 === $o['k'] ) {
				$gaps_bot[] = array( $o['p'] - $hw, $o['p'] + $hw );
			}
			if ( 3 === $o['k'] && 'F' === $o['t'] && $o['g']['flW'] / 2 > $R ) {
				$e          = sqrt( ( $o['g']['flW'] / 2 ) ** 2 - $R * $R );
				$gaps_top[] = array( $o['p'] - $e, $o['p'] + $e );
				$gaps_bot[] = array( $o['p'] - $e, $o['p'] + $e );
			}
		}
		$this->gap_line( $tA, $L - $tB, $R, $gaps_top );
		$this->gap_line( $tA, $L - $tB, -$R, $gaps_bot );
		if ( ! $fa ) {
			$this->line( 0, -$R, 0, $R );
		}
		if ( ! $fb ) {
			$this->line( $L, -$R, $L, $R );
		}
		$front_flange = function ( $f, $x0 ) use ( $R ) {
			$this->rect( $x0, -$f['D'] / 2, $x0 + $f['t'], $f['D'] / 2 );
			$this->line( $x0, $R, $x0 + $f['t'], $R, 'HIDDEN' );
			$this->line( $x0, -$R, $x0 + $f['t'], -$R, 'HIDDEN' );
			foreach ( self::hole_offsets( $f ) as $yc ) {
				$this->line( $x0, $yc + $f['hole'] / 2, $x0 + $f['t'], $yc + $f['hole'] / 2, 'HIDDEN' );
				$this->line( $x0, $yc - $f['hole'] / 2, $x0 + $f['t'], $yc - $f['hole'] / 2, 'HIDDEN' );
			}
		};
		$yLow = -$dnX;
		$tdim = function ( $x0, $t, $left ) use ( $yLow, $th, $Dmax ) {
			$y = $yLow - $th * 0.9;
			$this->line( $x0, $y, $x0 + $t, $y, 'DIM' );
			$this->arrow( $x0, $y, 0 );
			$this->arrow( $x0 + $t, $y, M_PI );
			$this->line( $x0, -$Dmax / 2 + $th * 0.2, $x0, $y - $th * 0.4, 'DIM' );
			$this->line( $x0 + $t, -$Dmax / 2 + $th * 0.2, $x0 + $t, $y - $th * 0.4, 'DIM' );
			$this->text( $left ? $x0 - $th * 0.5 : $x0 + $t + $th * 0.5, $y - $th * 0.35, $th * 0.8, HTB_Core::n( $t ) . ' THK', $left ? 'R' : 'L', 'DIM' );
		};
		if ( $fa ) {
			$tdim( 0, $fa['t'], true );
		}
		if ( $fb ) {
			$tdim( $L - $fb['t'], $fb['t'], false );
		}
		if ( $fa ) {
			$front_flange( $fa, 0 );
		}
		if ( $fb ) {
			$front_flange( $fb, $L - $fb['t'] );
		}
		$this->line( 0, $r, $L, $r, 'HIDDEN' );
		$this->line( 0, -$r, $L, -$r, 'HIDDEN' );
		$this->line( -$th * 2, 0, $L + $th * 2, 0, 'CENTRE' );
		$this->hdim( 0, $L, $yLow, $yLow - $th * 4.2, HTB_Core::n( $L ) . ' F/F' );

		// Pipe size callout placed clear of off-takes.
		$busy = array();
		foreach ( $OT as $o ) {
			$w      = ! empty( $o['g']['flW'] ) ? $o['g']['flW'] : $o['g']['w'];
			$busy[] = array( $o['p'] - $w / 2 - $th * 12, $o['p'] + $w / 2 + $th );
		}
		$xm   = ( $tA + $L - $tB ) / 2;
		$free = function ( $x ) use ( $busy ) {
			foreach ( $busy as list( $a, $b ) ) {
				if ( ! ( $x < $a || $x > $b ) ) {
					return false;
				}
			}
			return true;
		};
		if ( ! $free( $xm ) ) {
			$cands = array( $tA + $th * 3 );
			foreach ( $busy as $b ) {
				$cands[] = $b[1] + $th;
			}
			$cands = array_values( array_filter( $cands, fn( $x ) => $x < $L - $tB - $th * 14 && $free( $x ) ) );
			if ( $cands ) {
				$xm = $cands[0];
			}
		}
		$this->line( $xm, -$R, $xm, $R, 'DIM' );
		$this->arrow( $xm, -$R, M_PI / 2 );
		$this->arrow( $xm, $R, -M_PI / 2 );
		$this->text( $xm + $th * 0.6, $th * 0.3, $th * 0.85, 'Ø' . HTB_Core::n( $od ) . ' OD × ' . HTB_Core::fixed( $d['wt'], 2 ) . ' WALL', 'L', 'DIM' );
		$this->text( $xm + $th * 0.6, -$th * 1.3, $th * 0.85, 'BORE Ø' . HTB_Core::fixed( $d['id'], 1 ), 'L', 'DIM' );

		// Off-takes in the front view.
		foreach ( $OT as $i => $o ) {
			$g     = $o['g'];
			$p     = $o['p'];
			$tag   = 'OT' . ( $i + 1 );
			$label = 'S' === $o['t'] ? $o['s'] . ' BSP' : 'DN' . $o['s'] . ' ' . $upper( HTB_Core::FLANGES[ $o['f'] ]['short'] );
			if ( 12 === $o['k'] || 6 === $o['k'] ) {
				$sg = 12 === $o['k'] ? 1 : -1;
				$Y  = fn( $v ) => $v * $sg;
				$hw = $g['w'] / 2;
				// Intersection curve with the main pipe.
				$pts = array();
				for ( $j = 0; $j < 25; $j++ ) {
					$ph    = -M_PI / 2 + M_PI * $j / 24;
					$z     = $hw * cos( $ph );
					$pts[] = array( $p + $hw * sin( $ph ), $Y( sqrt( max( 0, $R * $R - $z * $z ) ) ) );
				}
				$this->poly( $pts, false );
				if ( 'S' === $o['t'] ) {
					$this->line( $p - $hw, $Y( $R ), $p - $hw, $Y( $g['top'] ) );
					$this->line( $p + $hw, $Y( $R ), $p + $hw, $Y( $g['top'] ) );
					$this->line( $p - $hw, $Y( $g['top'] ), $p + $hw, $Y( $g['top'] ) );
					$this->line( $p - $g['bore'] / 2, $Y( $g['top'] ), $p - $g['bore'] / 2, $Y( $r ), 'HIDDEN' );
					$this->line( $p + $g['bore'] / 2, $Y( $g['top'] ), $p + $g['bore'] / 2, $Y( $r ), 'HIDDEN' );
				} else {
					$f  = $g['f'];
					$yb = $g['top'] - $f['t'];
					$this->line( $p - $hw, $Y( $R ), $p - $hw, $Y( $yb ) );
					$this->line( $p + $hw, $Y( $R ), $p + $hw, $Y( $yb ) );
					$this->rect( $p - $f['D'] / 2, $Y( $yb ), $p + $f['D'] / 2, $Y( $g['top'] ) );
					$this->line( $p - $hw, $Y( $yb ), $p - $hw, $Y( $g['top'] ), 'HIDDEN' );
					$this->line( $p + $hw, $Y( $yb ), $p + $hw, $Y( $g['top'] ), 'HIDDEN' );
					$this->line( $p - $g['bid'] / 2, $Y( $g['top'] ), $p - $g['bid'] / 2, $Y( $r ), 'HIDDEN' );
					$this->line( $p + $g['bid'] / 2, $Y( $g['top'] ), $p + $g['bid'] / 2, $Y( $r ), 'HIDDEN' );
					foreach ( self::hole_offsets( $f ) as $xc ) {
						$this->line( $p + $xc - $f['hole'] / 2, $Y( $yb ), $p + $xc - $f['hole'] / 2, $Y( $g['top'] ), 'HIDDEN' );
						$this->line( $p + $xc + $f['hole'] / 2, $Y( $yb ), $p + $xc + $f['hole'] / 2, $Y( $g['top'] ), 'HIDDEN' );
					}
				}
				$this->line( $p, $Y( $r * 0.2 ), $p, $Y( $g['top'] + $th * 1.5 ), 'CENTRE' );
				$wx = ( 'F' === $o['t'] ? $g['f']['D'] : $g['w'] ) / 2;
				$this->vdim( 0, $Y( $g['top'] ), $p + $wx, $p + $wx + $th * 2.5, 'F' === $o['t'] ? HTB_Core::n( $g['top'] ) : HTB_Core::fixed( $g['top'], 0 ) );
				$this->text( $p - $wx - $th * 0.6, $Y( $g['top'] ) - $th * 0.4, $th * 0.85, "{$tag}  {$label}", 'R', 'TEXT' );
			} else {
				$lay = 3 === $o['k'] ? 'OUTLINE' : 'HIDDEN';
				if ( 'S' === $o['t'] ) {
					$this->circle( $p, 0, $g['w'] / 2, $lay );
					$this->circle( $p, 0, $g['bore'] / 2, $lay );
				} else {
					$f = $g['f'];
					$this->circle( $p, 0, $f['D'] / 2, $lay );
					$this->circle( $p, 0, $f['pcd'] / 2, 'CENTRE' );
					$this->circle( $p, 0, $g['w'] / 2, $lay );
					$this->circle( $p, 0, $g['bid'] / 2, $lay );
					foreach ( self::hole_angles( $f ) as $t ) {
						$this->circle( $p + $f['pcd'] / 2 * cos( $t ), $f['pcd'] / 2 * sin( $t ), $f['hole'] / 2, $lay );
					}
				}
				$rr = ( 'F' === $o['t'] ? $g['f']['D'] : $g['w'] ) / 2;
				$this->line( $p, -$rr - $th, $p, $rr + $th, 'CENTRE' );
				$this->text( $p + $rr * 0.72 + $th * 0.3, $rr * 0.72 + $th * 0.3, $th * 0.85, "{$tag}  {$label}  {$o['k']} O'CLOCK", 'L', 'TEXT' );
			}
		}

		// Position dimensions from End A, stacked above the front view.
		$sorted = $OT;
		usort( $sorted, fn( $p, $q ) => $p['p'] <=> $q['p'] );
		foreach ( $sorted as $j => $o ) {
			$this->hdim( 0, $o['p'], $upX, $upX + $th * ( 2.6 + $j * 2.2 ), HTB_Core::n( $o['p'] ) );
		}
		$y_title = $upX + $th * ( 2.6 + count( $OT ) * 2.2 ) + $th * 0.8;
		$this->text( $L / 2, $y_title, $th * 1.3, 'FRONT VIEW', 'C' );
		$this->text( 0, $Dmax / 2 + $th * 0.5, $th * 0.8, 'END A', 'L' );
		$this->text( $L, $Dmax / 2 + $th * 0.5, $th * 0.8, 'END B', 'R' );

		// ---- END VIEWS (third angle: view of End B to the right, End A to the left).
		// From End B the 3 o'clock side (+z) appears on the left; from End A on the right.
		$end_view = function ( $f, $cx, $label, $from_b ) use ( $OT, $R, $r, $od, $th, $reach, $upper ) {
			$big = $f ? $f['D'] / 2 : $R;
			foreach ( $OT as $o ) {
				$g    = $o['g'];
				$th0  = HTB_Core::clock_angle( $o['k'] );
				$ux   = $from_b ? -sin( $th0 ) : sin( $th0 );
				$uy   = cos( $th0 );
				$vx   = -$uy;
				$vy   = $ux;
				$p2   = fn( $a, $b ) => array( $cx + $ux * $a + $vx * $b, $uy * $a + $vy * $b );
				$segs = array();
				$seg  = function ( $a1, $b1, $a2, $b2 ) use ( &$segs, $p2 ) {
					$segs[] = array_merge( $p2( $a1, $b1 ), $p2( $a2, $b2 ) );
				};
				if ( 'S' === $o['t'] ) {
					$hw = $g['w'] / 2;
					$seg( $g['r0'], -$hw, $g['top'], -$hw );
					$seg( $g['r0'], $hw, $g['top'], $hw );
					$seg( $g['top'], -$hw, $g['top'], $hw );
				} else {
					$hw = $g['w'] / 2;
					$fr = $g['f']['D'] / 2;
					$yb = $g['top'] - $g['f']['t'];
					$seg( $g['r0'], -$hw, $yb, -$hw );
					$seg( $g['r0'], $hw, $yb, $hw );
					$seg( $yb, -$fr, $yb, $fr );
					$seg( $g['top'], -$fr, $g['top'], $fr );
					$seg( $yb, -$fr, $g['top'], -$fr );
					$seg( $yb, $fr, $g['top'], $fr );
				}
				foreach ( $segs as list( $x1, $y1, $x2, $y2 ) ) {
					foreach ( self::split_circle( $x1, $y1, $x2, $y2, $cx, 0, $big ) as list( $a1, $b1, $a2, $b2, $inside ) ) {
						$this->line( $a1, $b1, $a2, $b2, $inside ? 'HIDDEN' : 'OUTLINE' );
					}
				}
			}
			if ( $f ) {
				$this->circle( $cx, 0, $f['D'] / 2 );
				$this->circle( $cx, 0, $f['pcd'] / 2, 'CENTRE' );
				foreach ( self::hole_angles( $f ) as $t ) {
					$this->circle( $cx + $f['pcd'] / 2 * sin( $t ), $f['pcd'] / 2 * cos( $t ), $f['hole'] / 2 );
				}
			}
			$this->circle( $cx, 0, $R );
			$this->circle( $cx, 0, $r );
			$reach_x = $big;
			foreach ( $OT as $o ) {
				if ( 3 === $o['k'] || 9 === $o['k'] ) {
					$reach_x = max( $reach_x, $o['g']['top'] );
				}
			}
			$low  = max( $big, $reach( 6 ) );
			$high = max( $big, $reach( 12 ) );
			$this->vdim( -$big, $big, $cx + $big * 0.3, $cx + $reach_x + $th * 2.5, 'Ø' . HTB_Core::n( $f ? $f['D'] : $od ) );
			if ( $f ) {
				$this->text( $cx, -$low - $th * 2.2, $th * 0.85, "{$f['n']} × Ø{$f['hole']} HOLES ON {$f['pcd']} PCD", 'C' );
				$this->text( $cx, -$low - $th * 3.6, $th * 0.85, $upper( $f['name'] ) . ", {$f['t']} THK", 'C' );
			} else {
				$this->text( $cx, -$low - $th * 2.2, $th * 0.85, 'PLAIN END', 'C' );
			}
			$this->line( $cx - $big - $th, 0, $cx + $big + $th, 0, 'CENTRE' );
			$this->line( $cx, -$big - $th, $cx, $big + $th, 'CENTRE' );
			$this->text( $cx, $high + $th * 1.5, $th * 1.3, $label, 'C' );
		};
		$side_reach = max( $reach( 3 ), $reach( 9 ) );
		$half_b     = max( ( $fb ? $fb['D'] : $od ) / 2, $side_reach );
		$half_a     = max( ( $fa ? $fa['D'] : $od ) / 2, $side_reach );
		$end_view( $fb, $L + $gap + $half_b, 'END VIEW B', true );
		if ( $c['a'] !== $c['b'] || $OT ) {
			$end_view( $fa, -$gap - $half_a - $th * 4, 'END VIEW A', false );
		}

		// ---- ISOMETRIC VIEW with hidden-line removal (convex hull occlusion).
		$view  = self::view();
		$front = array();
		$back  = array();
		foreach ( $OT as $o ) {
			$g     = $o['g'];
			$a     = HTB_Core::clock_angle( $o['k'] );
			$u     = array( 0, cos( $a ), sin( $a ) );
			$base  = array( $o['p'], 0, 0 );
			$parts = array();
			if ( 'S' === $o['t'] ) {
				$bore    = $g['bore'];
				$parts[] = self::cyl( self::add( $base, $u, $g['r0'] ), self::add( $base, $u, $g['top'] ), $g['w'] / 2, fn( $cc, $uu ) => array( self::circ3( $cc, $uu, $bore / 2 ) ), array( false, true ) );
			} else {
				$parts[] = self::cyl( self::add( $base, $u, $g['r0'] ), self::add( $base, $u, $g['top'] - $g['f']['t'] ), $g['w'] / 2, null, array( false, false ) );
				$fl      = self::cyl( self::add( $base, $u, $g['top'] - $g['f']['t'] ), self::add( $base, $u, $g['top'] ), $g['f']['D'] / 2, null, array( true, true ) );
				if ( $fl['drawFace'] ) {
					$toward      = self::dot( $u, $view ) > 0;
					$fn          = $toward ? self::flange_feats( $g['f'], $g['bid'] / 2, $g['w'] / 2 ) : self::flange_feats( $g['f'], 0, $g['w'] / 2 );
					$fl['feats'] = $fn( $toward ? self::add( $base, $u, $g['top'] ) : self::add( $base, $u, $g['top'] - $g['f']['t'] ), $u );
				} else {
					$fl['feats'] = array();
				}
				$parts[] = $fl;
			}
			if ( self::dot( $u, $view ) > 0 ) {
				array_push( $front, ...$parts );
			} else {
				array_push( $back, ...$parts );
			}
		}
		$by_depth = fn( $p, $q ) => $p['depth'] <=> $q['depth'];
		usort( $front, $by_depth );
		usort( $back, $by_depth );
		$solids  = array();
		$pipe_x0 = $fa ? $fa['t'] : 0;
		$pipe_x1 = $fb ? $L - $fb['t'] : $L;
		if ( $fa ) {
			$solids[] = self::cyl( array( 0, 0, 0 ), array( $fa['t'], 0, 0 ), $fa['D'] / 2, self::flange_feats( $fa, $r, $R ) );
		}
		array_push( $solids, ...$back );
		$solids[] = self::cyl( array( $pipe_x0, 0, 0 ), array( $pipe_x1, 0, 0 ), $R, ! $fb ? fn( $cc, $u ) => array( self::circ3( $cc, $u, $r ) ) : null );
		array_push( $solids, ...$front );
		if ( $fb ) {
			$solids[] = self::cyl( array( $L - $fb['t'], 0, 0 ), array( $L, 0, 0 ), $fb['D'] / 2, self::flange_feats( $fb, $r, $R ) );
		}
		$iso = array();
		$ns  = count( $solids );
		foreach ( $solids as $k => $s ) {
			$occ = array();
			for ( $m = $k + 1; $m < $ns; $m++ ) {
				$occ[] = $solids[ $m ]['h'];
			}
			$hn = count( $s['h'] );
			foreach ( $s['h'] as $i => $p ) {
				self::add_visible( $iso, $p, $s['h'][ ( $i + 1 ) % $hn ], $occ );
			}
			if ( false !== $s['drawFace'] ) {
				self::iso_ring( $iso, $s['visE'], $occ, $s['onHull'] );
			}
			foreach ( $s['feats'] as $e ) {
				self::iso_ring( $iso, $e, $occ );
			}
		}
		// Place the iso view below the front view.
		$ib = array( INF, INF, -INF, -INF );
		foreach ( $iso as list( $x1, $y1, $x2, $y2 ) ) {
			$ib = array( min( $ib[0], $x1, $x2 ), min( $ib[1], $y1, $y2 ), max( $ib[2], $x1, $x2 ), max( $ib[3], $y1, $y2 ) );
		}
		$front_bottom = $yLow - $th * 7;
		$ox           = ( $L / 2 ) - ( $ib[0] + $ib[2] ) / 2;
		$oy           = $front_bottom - $gap - $th * 2 - $ib[3];
		foreach ( $iso as list( $x1, $y1, $x2, $y2, $layer ) ) {
			$this->line( $x1 + $ox, $y1 + $oy, $x2 + $ox, $y2 + $oy, $layer );
		}
		$this->text( $L / 2, $ib[1] + $oy - $th * 2.5, $th * 1.3, 'ISOMETRIC VIEW', 'C' );

		// ---- BORDER + TITLE BLOCK.
		$m   = $th * 3;
		$bx0 = $this->bb[0] - $m;
		$by0 = $this->bb[1] - $m;
		$bx1 = $this->bb[2] + $m;
		$by1 = $this->bb[3] + $m;

		$rows   = array();
		$rows[] = array( 'HYDROMET  —  FLANGED THIMBLE', 1.4 );
		$rows[] = array( "DN{$c['dn']} × " . HTB_Core::n( $L ) . " FACE TO FACE      CODE {$d['base']}", 1 );
		if ( $OT ) {
			$rows[] = array( "DESIGN CODE {$d['code']}", 0.8 );
		}
		$rows[] = array( 'PIPE: 316 STAINLESS SCH10S  Ø' . HTB_Core::n( $od ) . ' × ' . HTB_Core::fixed( $d['wt'], 2 ) . ' WALL', 0.85 );
		$rows[] = array( 'END A: ' . $upper( HTB_Core::end_text( $fa ) ), 0.85 );
		$rows[] = array( 'END B: ' . $upper( HTB_Core::end_text( $fb ) ), 0.85 );
		foreach ( $OT as $i => $o ) {
			$rows[] = array( 'OT' . ( $i + 1 ) . ': ' . $upper( HTB_Core::ot_text( $o ) ), 0.85 );
		}
		$rows[] = array( 'APPROX. MASS ' . HTB_Core::fixed( $d['mass'], 1 ) . " kg     ALL DIMENSIONS IN mm     THIRD ANGLE PROJECTION     CLOCK POSITIONS VIEWED FROM END A     {$date_str}", 0.75 );
		$rows[] = array( 'FOR QUOTATION PURPOSES ONLY — NOT FOR CONSTRUCTION. FINAL DRAWING ISSUED WITH ORDER ACKNOWLEDGEMENT.', 0.75 );

		$tb_h = $th * ( count( $rows ) * 1.65 + 1.6 );
		$tb_w = max( $th * 78, ( $bx1 - $bx0 ) * 0.55 );
		$y0   = $by0 - $tb_h;
		$this->rect( $bx0, $y0, $bx1, $by1, 'BORDER' );
		$tx = $bx1 - $tb_w;
		$this->rect( $tx, $y0, $bx1, $by0, 'BORDER' );
		$ty = $by0 - $th * 2.2;
		foreach ( $rows as list( $s, $k ) ) {
			$this->text( $tx + $th, $ty, $th * $k, $s, 'L' );
			$ty -= $th * 1.65;
		}

		return array(
			'ents' => $this->ents,
			'box'  => array( $bx0, $y0, $bx1, $by1 ),
			'th'   => $th,
		);
	}
}
