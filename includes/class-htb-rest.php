<?php
/**
 * POST /wp-json/hydromet/v1/thimble-quote
 *
 * The browser's code, spec and DXF are never trusted: the design is re-normalised and the spec text and
 * DXF are rebuilt here from the submitted configuration. Only the model picture comes from the browser,
 * and it is checked and re-encoded as a PNG first.
 *
 * @package Hydromet_Thimble_Builder
 */

defined( 'ABSPATH' ) || exit;

final class HTB_Rest {

	const MAX_BODY  = 12 * 1024 * 1024; // The browser also sends its own DXF, which is ignored.
	const MAX_IMAGE = 6 * 1024 * 1024;

	public static function register_routes() {
		register_rest_route(
			'hydromet/v1',
			'/thimble-quote',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Public form: protected by validation, honeypot and rate limits.
			)
		);
	}

	/**
	 * Rate limits. Change with the hydromet_thimble_rate_limits filter.
	 * Each entry: [ max, window in seconds ].
	 */
	private static function limits() {
		return apply_filters(
			'hydromet_thimble_rate_limits',
			array(
				'attempts_ip'  => array( 20, HOUR_IN_SECONDS ),  // Any request, valid or not.
				'sent_ip_hour' => array( 5, HOUR_IN_SECONDS ),   // Accepted requests per connection.
				'sent_ip_day'  => array( 15, DAY_IN_SECONDS ),
				'sent_email'   => array( 5, DAY_IN_SECONDS ),    // Accepted requests per customer email.
				'sent_all'     => array( 150, DAY_IN_SECONDS ),  // Whole site, to cap total mail volume.
			)
		);
	}

	/**
	 * Visitor IP. Behind Cloudflare or another proxy every visitor shares the proxy's address, so set this
	 * from the trusted header, e.g. add_filter( 'hydromet_thimble_client_ip', fn() => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' );
	 */
	private static function client_ip() {
		$ip = apply_filters( 'hydromet_thimble_client_ip', $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	// Fixed-window counters in transients.
	private static function rl_key( $bucket, $id, $window ) {
		return 'htb_rl_' . md5( $bucket . '|' . $id . '|' . floor( time() / $window ) );
	}

	private static function under_limit( $bucket, $id ) {
		list( $max, $window ) = self::limits()[ $bucket ];
		return (int) get_transient( self::rl_key( $bucket, $id, $window ) ) < $max;
	}

	private static function bump( $bucket, $id ) {
		list( , $window ) = self::limits()[ $bucket ];
		$key             = self::rl_key( $bucket, $id, $window );
		set_transient( $key, (int) get_transient( $key ) + 1, $window );
	}

	/** The browser shows this as "Sorry, that didn’t go through: {message}. Please try again, or call us…". */
	private static function fail( $message, $status ) {
		return new WP_REST_Response(
			array(
				'ok'      => false,
				'message' => $message,
			),
			$status
		);
	}

	private static function str( $v, $max, $multiline = false ) {
		if ( ! is_string( $v ) && ! is_int( $v ) && ! is_float( $v ) ) {
			return '';
		}
		$v = $multiline ? sanitize_textarea_field( (string) $v ) : sanitize_text_field( (string) $v );
		return trim( mb_substr( $v, 0, $max ) );
	}

	/** Decode, check and re-encode the model picture. Returns PNG bytes or ''. */
	private static function image_png( $data ) {
		$prefix = 'data:image/png;base64,';
		if ( ! is_string( $data ) || 0 !== strpos( $data, $prefix ) || strlen( $data ) > self::MAX_IMAGE * 4 / 3 + 64 ) {
			return '';
		}
		$bin = base64_decode( substr( $data, strlen( $prefix ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! $bin || strlen( $bin ) > self::MAX_IMAGE ) {
			return '';
		}
		$info = @getimagesizefromstring( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $info || IMAGETYPE_PNG !== $info[2] || $info[0] > 4096 || $info[1] > 4096 ) {
			return '';
		}
		if ( function_exists( 'imagecreatefromstring' ) ) { // Re-encode so only pixel data is passed on.
			$im = @imagecreatefromstring( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $im ) {
				return '';
			}
			imagesavealpha( $im, true );
			ob_start();
			imagepng( $im, null, 6 );
			$bin = (string) ob_get_clean();
			imagedestroy( $im );
		}
		return $bin;
	}

	/** Builder page URL from the Referer, if it is on this site. */
	private static function builder_url( WP_REST_Request $req, $code ) {
		$ref  = (string) $req->get_header( 'referer' );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $ref || wp_parse_url( $ref, PHP_URL_HOST ) !== $host ) {
			return '';
		}
		$base = strtok( strtok( $ref, '#' ), '?' );
		return esc_url_raw( $base ) . '#' . $code;
	}

	private static function temp_file( $data ) {
		$path = tempnam( get_temp_dir(), 'htb' );
		if ( ! $path || false === file_put_contents( $path, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return '';
		}
		return $path;
	}

	public static function handle( WP_REST_Request $req ) {
		$ip = self::client_ip();
		if ( ! self::under_limit( 'attempts_ip', $ip ) ) {
			return self::fail( 'there have been too many attempts from your connection in the last hour', 429 );
		}
		self::bump( 'attempts_ip', $ip );

		if ( strlen( $req->get_body() ) > self::MAX_BODY ) {
			return self::fail( 'the request was too large', 413 );
		}
		$p = $req->get_json_params();
		if ( ! is_array( $p ) ) {
			return self::fail( 'the request could not be read', 400 );
		}

		// Honeypot: look successful, send nothing.
		if ( ! empty( $p['website'] ) ) {
			return rest_ensure_response(
				array(
					'ok'  => true,
					'ref' => 'HTQ-' . strtoupper( wp_generate_password( 6, false ) ),
				)
			);
		}

		// ---- contact details
		$c       = is_array( $p['contact'] ?? null ) ? $p['contact'] : array();
		$name    = self::str( $c['name'] ?? '', 100 );
		$company = self::str( $c['company'] ?? '', 120 );
		$email   = sanitize_email( self::str( $c['email'] ?? '', 190 ) );
		$phone   = mb_substr( preg_replace( '/[^0-9+() .\-]/', '', self::str( $c['phone'] ?? '', 60 ) ), 0, 40 );
		$post    = self::str( $c['postcode'] ?? '', 10 );
		$notes   = self::str( $p['notes'] ?? '', 3000, true );
		$qty_raw = HTB_Core::num( $p['qty'] ?? null );
		$qty     = ( is_finite( $qty_raw ) && floor( $qty_raw ) == $qty_raw ) ? (int) $qty_raw : 0;

		if ( '' === $name ) {
			return self::fail( 'please enter your name', 400 );
		}
		if ( ! $email || ! is_email( $email ) ) {
			return self::fail( 'please enter a valid email address', 400 );
		}
		if ( $qty < 1 || $qty > 10000 ) {
			return self::fail( 'please enter a quantity between 1 and 10,000', 400 );
		}

		$email_id = strtolower( $email );
		if ( ! self::under_limit( 'sent_ip_hour', $ip ) || ! self::under_limit( 'sent_ip_day', $ip ) ) {
			return self::fail( 'we have already received several requests from your connection recently', 429 );
		}
		if ( ! self::under_limit( 'sent_email', $email_id ) ) {
			return self::fail( 'we have already received several requests for this email address today', 429 );
		}
		if ( ! self::under_limit( 'sent_all', 'site' ) ) {
			return self::fail( 'our quote form is very busy right now', 429 );
		}

		// ---- recalculate the design on the server
		$n         = HTB_Core::normalise( $p['config'] ?? null );
		$cfg       = HTB_Core::config( $n );
		$d         = HTB_Core::describe( $cfg );
		$code      = $d['code'];
		$submitted = is_string( $p['code'] ?? null ) ? substr( preg_replace( '/[^A-Z0-9\-]/', '', strtoupper( $p['code'] ) ), 0, 200 ) : '';
		$checks    = $n['notes'];
		if ( $n['note'] ) {
			array_unshift( $checks, $n['note'] );
		}
		if ( $submitted !== $code ) {
			$checks[] = 'The browser sent design code ' . ( $submitted ? $submitted : '(none)' ) . '. This request uses the server-checked design above.';
		}
		$image = self::image_png( $p['image'] ?? '' );

		self::bump( 'sent_ip_hour', $ip );
		self::bump( 'sent_ip_day', $ip );
		self::bump( 'sent_email', $email_id );
		self::bump( 'sent_all', 'site' );

		// ---- text
		$spec   = array(
			"Size: DN{$cfg['dn']} × {$cfg['len']} mm face to face",
			'Pipe: 316 stainless Sch10S Ø' . HTB_Core::n( $d['od'] ) . ' × ' . HTB_Core::fixed( $d['wt'], 2 ) . ', bore Ø' . HTB_Core::fixed( $d['id'], 1 ),
			'End A: ' . HTB_Core::end_text( $d['fa'] ),
			'End B: ' . HTB_Core::end_text( $d['fb'] ),
		);
		foreach ( $d['ot'] as $i => $o ) {
			$spec[] = 'Off-take ' . ( $i + 1 ) . ': ' . HTB_Core::ot_text( $o );
		}
		$spec[]  = 'Approx. mass each: ' . HTB_Core::fixed( $d['mass'], 1 ) . ' kg';
		$url     = self::builder_url( $req, $code );
		$from    = array_filter(
			array(
				'From: ' . $name . ( $company ? ', ' . $company : '' ),
				'Email: ' . $email,
				$phone ? 'Phone: ' . $phone : '',
				$post ? 'Deliver to postcode: ' . $post : '',
			)
		);
		$compose = function ( $ref, $admin_link, $has_image ) use ( $code, $spec, $qty, $from, $notes, $checks, $url ) {
			$l   = array( "Thimble quote request {$ref} — {$code}", '' );
			$l   = array_merge( $l, $spec, array( "Quantity: {$qty}", '' ), $from );
			$l[] = '';
			if ( $notes ) {
				$l[] = 'Notes:';
				$l[] = $notes;
				$l[] = '';
			}
			if ( $checks ) {
				$l[] = 'Design checks:';
				foreach ( $checks as $ch ) {
					$l[] = '- ' . $ch;
				}
				$l[] = '';
			}
			if ( $url ) {
				$l[] = 'Open this design: ' . $url;
			}
			if ( $admin_link ) {
				$l[] = 'Saved in WordPress: ' . $admin_link;
			}
			$l[] = 'Attached: Hydromet ' . $code . '.dxf' . ( $has_image ? ', model picture' : '' );
			return implode( "\n", $l );
		};

		// ---- backup record first, so it exists even if mail fails
		$saved_id = HTB_Quotes::save(
			"Thimble quote — {$name}" . ( $company ? ", {$company}" : '' ),
			$compose( '(pending)', '', (bool) $image ),
			array(
				'_htb_code'        => $code,
				'_htb_config'      => wp_json_encode( $cfg ),
				'_htb_email'       => $email,
				'_htb_qty'         => $qty,
				'_htb_builder_url' => $url,
			)
		);
		$ref  = $saved_id ? 'HTQ-' . str_pad( (string) $saved_id, 5, '0', STR_PAD_LEFT ) : 'HTQ-' . strtoupper( wp_generate_password( 6, false ) );
		$body = $compose( $ref, $saved_id ? admin_url( 'post.php?post=' . $saved_id . '&action=edit' ) : '', (bool) $image );

		// ---- attachments
		$dxf_name = "Hydromet {$code}.dxf";
		$dxf_path = self::temp_file( HTB_Core::build_dxf( $cfg, wp_date( 'd/m/Y' ) ) );
		$img_path = $image ? self::temp_file( $image ) : '';
		$sales_at = array_filter(
			array(
				$dxf_name                   => $dxf_path,
				"Hydromet {$code} model.png" => $img_path,
			)
		);

		$mail_error = '';
		$catch      = function ( $err ) use ( &$mail_error ) {
			$mail_error = $err instanceof WP_Error ? $err->get_error_message() : 'unknown error';
		};
		add_action( 'wp_mail_failed', $catch );

		$sales_ok = wp_mail(
			htb_sales_email(),
			"Thimble quote request {$ref}: {$code} (qty {$qty})",
			$body,
			array( 'Reply-To: ' . $email ),
			$sales_at
		);

		// Customer copy: fixed wording plus the server-built spec. Their free text is not echoed back,
		// so the form can't be used to send someone else arbitrary content.
		$cust_body = implode(
			"\n",
			array_merge(
				array(
					'Thanks for your quote request. Our sales team will come back to you with price and lead time.',
					'',
					'Reference: ' . $ref,
					'Design code: ' . $code,
					'Quantity: ' . $qty,
					'',
				),
				$spec,
				array( '' ),
				$url ? array( 'Reopen your design: ' . $url ) : array(),
				array(
					'The DXF drawing is attached. It is for quotation purposes only, not for construction.',
					'',
					'If you did not request this, you can ignore this email.',
					'',
					'Hydromet',
					home_url( '/' ),
				)
			)
		);
		$cust_ok = wp_mail(
			$email,
			"Your Hydromet thimble quote request {$ref}",
			$cust_body,
			array( 'Reply-To: ' . htb_sales_email() ),
			$dxf_path ? array( $dxf_name => $dxf_path ) : array()
		);

		remove_action( 'wp_mail_failed', $catch );
		foreach ( array( $dxf_path, $img_path ) as $f ) {
			if ( $f && file_exists( $f ) ) {
				wp_delete_file( $f );
			}
		}

		HTB_Quotes::update(
			$saved_id,
			array(
				'post_title'   => "{$ref} · {$code} · {$name}" . ( $company ? ", {$company}" : '' ),
				'post_content' => $body,
			),
			array(
				'_htb_ref'           => $ref,
				'_htb_sales_mail'    => $sales_ok ? 'sent' : 'failed',
				'_htb_customer_mail' => $cust_ok ? 'sent' : 'failed',
				'_htb_mail_error'    => $mail_error,
			)
		);

		if ( ! $sales_ok ) {
			error_log( "Hydromet thimble builder: sales email for {$ref} failed: {$mail_error}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( ! $saved_id ) {
				return self::fail( 'we could not send your request just now', 500 );
			}
		}

		return rest_ensure_response(
			array(
				'ok'   => true,
				'ref'  => $ref,
				'code' => $code,
			)
		);
	}
}
