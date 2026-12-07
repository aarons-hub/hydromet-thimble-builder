<?php
/**
 * Backup store: every quote request is saved as a private "Thimble quote" record, so nothing is lost
 * if an email goes missing. Visible to Editors and Administrators only.
 *
 * Turn off with: add_filter( 'hydromet_thimble_save_backup', '__return_false' );
 *
 * @package Hydromet_Thimble_Builder
 */

defined( 'ABSPATH' ) || exit;

final class HTB_Quotes {

	const TYPE = 'htb_quote';
	const CAP  = 'edit_others_posts';

	public static function hooks() {
		add_action( 'add_meta_boxes_' . self::TYPE, array( __CLASS__, 'meta_boxes' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_htb_dxf', array( __CLASS__, 'download_dxf' ) );
		add_action( 'admin_notices', array( __CLASS__, 'failed_notice' ) );
		// Every record is private, so drop WordPress's "Private:" title prefix.
		add_filter( 'private_title_format', fn( $format, $post ) => self::TYPE === get_post_type( $post ) ? '%s' : $format, 10, 2 );
	}

	public static function register_post_type() {
		$cap = self::CAP;
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => 'Thimble quotes',
					'singular_name' => 'Thimble quote',
					'menu_name'     => 'Thimble quotes',
					'all_items'     => 'All thimble quotes',
					'edit_item'     => 'Thimble quote',
					'search_items'  => 'Search thimble quotes',
					'not_found'     => 'No thimble quote requests yet.',
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'menu_icon'           => 'dashicons-clipboard',
				'menu_position'       => 26,
				'supports'            => false, // Read-only records: no title, editor or publish box.
				'map_meta_cap'        => false,
				'capabilities'        => array(
					'edit_post'              => $cap,
					'read_post'              => $cap,
					'delete_post'            => 'delete_others_posts',
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'edit_published_posts'   => $cap,
					'edit_private_posts'     => $cap,
					'read_private_posts'     => $cap,
					'delete_posts'           => 'delete_others_posts',
					'delete_private_posts'   => 'delete_others_posts',
					'delete_published_posts' => 'delete_others_posts',
					'delete_others_posts'    => 'delete_others_posts',
					'publish_posts'          => 'do_not_allow',
					'create_posts'           => 'do_not_allow',
				),
			)
		);
	}

	/**
	 * @return int Post ID, or 0 if saving is off or failed.
	 */
	public static function save( $title, $body, array $meta ) {
		if ( ! apply_filters( 'hydromet_thimble_save_backup', true ) ) {
			return 0;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => self::TYPE,
				'post_status'  => 'private',
				'post_title'   => $title,
				'post_content' => $body,
				'meta_input'   => $meta,
			),
			true
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	public static function update( $id, array $fields, array $meta ) {
		if ( ! $id ) {
			return;
		}
		if ( $fields ) {
			wp_update_post( array_merge( array( 'ID' => $id ), $fields ) );
		}
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		delete_transient( 'htb_failed_count' );
	}

	public static function dxf_url( $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=htb_dxf&post=' . (int) $id ), 'htb_dxf_' . (int) $id );
	}

	// ---------- admin screens ----------

	public static function meta_boxes( $post ) {
		remove_meta_box( 'submitdiv', self::TYPE, 'side' );
		add_meta_box( 'htb_quote_body', 'Request', array( __CLASS__, 'box_body' ), self::TYPE, 'normal', 'high' );
		add_meta_box( 'htb_quote_status', 'Emails and drawing', array( __CLASS__, 'box_status' ), self::TYPE, 'side', 'high' );
	}

	public static function box_body( $post ) {
		echo '<h2 style="padding:0 0 8px;font-size:16px">' . esc_html( get_the_title( $post ) ) . '</h2>';
		echo '<pre style="white-space:pre-wrap;font:13px/1.5 ui-monospace,Consolas,monospace;margin:0">' . esc_html( $post->post_content ) . '</pre>';
	}

	public static function box_status( $post ) {
		$url = get_post_meta( $post->ID, '_htb_builder_url', true );
		echo '<p>' . wp_kses_post( self::mail_summary( $post->ID ) ) . '</p>';
		$err = get_post_meta( $post->ID, '_htb_mail_error', true );
		if ( $err ) {
			echo '<p style="color:#b32d2e">' . esc_html( $err ) . '</p>';
		}
		echo '<p><a class="button" href="' . esc_url( self::dxf_url( $post->ID ) ) . '">Download DXF</a></p>';
		if ( $url ) {
			echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Open in the builder</a></p>';
		}
	}

	private static function mail_summary( $id ) {
		$label = function ( $v ) {
			if ( 'sent' === $v ) {
				return 'sent';
			}
			if ( 'failed' === $v ) {
				return '<strong style="color:#b32d2e">FAILED</strong>';
			}
			return '–';
		};
		return 'Sales: ' . $label( get_post_meta( $id, '_htb_sales_mail', true ) ) . '<br>Customer: ' . $label( get_post_meta( $id, '_htb_customer_mail', true ) );
	}

	public static function columns( $cols ) {
		$date = $cols['date'] ?? null;
		unset( $cols['date'] );
		$cols['htb_qty']    = 'Qty';
		$cols['htb_emails'] = 'Emails';
		if ( $date ) {
			$cols['date'] = $date;
		}
		return $cols;
	}

	public static function column( $col, $id ) {
		if ( 'htb_qty' === $col ) {
			echo (int) get_post_meta( $id, '_htb_qty', true );
		} elseif ( 'htb_emails' === $col ) {
			echo wp_kses_post( self::mail_summary( $id ) );
		}
	}

	public static function row_actions( $actions, $post ) {
		if ( self::TYPE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'] );
			$actions['htb_dxf'] = '<a href="' . esc_url( self::dxf_url( $post->ID ) ) . '">DXF</a>';
		}
		return $actions;
	}

	/** Rebuild the DXF from the saved design, so sales can get it even if the email never arrived. */
	public static function download_dxf() {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $id || ! current_user_can( self::CAP ) || self::TYPE !== get_post_type( $id ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'htb_dxf_' . $id );
		$cfg = json_decode( (string) get_post_meta( $id, '_htb_config', true ), true );
		$cfg = HTB_Core::config( HTB_Core::normalise( $cfg ) );
		$dxf = HTB_Core::build_dxf( $cfg, get_the_date( 'd/m/Y', $id ) );
		nocache_headers();
		header( 'Content-Type: application/dxf' );
		header( 'Content-Disposition: attachment; filename="Hydromet ' . HTB_Core::code_of( $cfg ) . '.dxf"' );
		header( 'Content-Length: ' . strlen( $dxf ) );
		echo $dxf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- DXF file.
		exit;
	}

	/** Warn on the dashboard and the quotes list if a request in the last 30 days never reached sales. */
	public static function failed_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( self::CAP ) || ! in_array( $screen->id, array( 'dashboard', 'edit-' . self::TYPE ), true ) ) {
			return;
		}
		$n = get_transient( 'htb_failed_count' );
		if ( false === $n ) {
			$q = new WP_Query(
				array(
					'post_type'      => self::TYPE,
					'post_status'    => 'private',
					'fields'         => 'ids',
					'posts_per_page' => 50,
					'no_found_rows'  => true,
					'date_query'     => array( array( 'after' => '30 days ago' ) ),
					'meta_query'     => array( array( 'key' => '_htb_sales_mail', 'value' => 'failed' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
			$n = count( $q->posts );
			set_transient( 'htb_failed_count', $n, 10 * MINUTE_IN_SECONDS );
		}
		if ( $n ) {
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">View thimble quotes</a></p></div>',
				esc_html( sprintf( '%d thimble quote request%s in the last 30 days could not be emailed to sales. They are saved in WordPress.', $n, 1 === $n ? '' : 's' ) ),
				esc_url( admin_url( 'edit.php?post_type=' . self::TYPE ) )
			);
		}
	}
}
