<?php
/**
 * Plugin Name: TXDVIL Status Layanan – Panel
 * Description: Panel pusat untuk mengatur status layanan website klien (aktif / peringatan / ditangguhkan) berdasarkan jatuh tempo kontrak. Pasang di website milik Anda sendiri. Website klien memakai plugin "Status Layanan".
 * Version: 1.0.0
 * Author: TXDVIL
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Text Domain: txsl-panel
 */

defined( 'ABSPATH' ) || exit;

final class TXSL_Panel {

	const VER  = '1.0.0';
	const OPT  = 'txslp_sites';
	const SET  = 'txslp_settings';
	const SLUG = 'txsl-panel';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'admin_post_txslp_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_txslp_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_txslp_settings', array( __CLASS__, 'handle_settings' ) );
	}

	/* ------------------------------------------------------------------ data */

	public static function sites() {
		$s = get_option( self::OPT, array() );
		return is_array( $s ) ? $s : array();
	}

	public static function put_sites( $sites ) {
		update_option( self::OPT, $sites, false );
	}

	public static function settings() {
		$d = array(
			'contact'     => '',
			'msg_suspend' => 'Layanan website ini sedang ditangguhkan sementara. Silakan hubungi pengelola website untuk informasi lebih lanjut.',
			'msg_warning' => 'Tagihan perpanjangan layanan website jatuh tempo pada {due}. Mohon diselesaikan agar website tidak ditangguhkan.',
			'msg_overdue' => 'Tagihan perpanjangan layanan website sudah lewat jatuh tempo ({due}). Website akan ditangguhkan pada {suspend_date} bila belum diselesaikan.',
		);
		$s = get_option( self::SET, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), $d );
	}

	/** Selisih hari dari hari ini ke tanggal jatuh tempo (negatif = lewat). */
	public static function days_left( $due ) {
		if ( ! $due || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ) {
			return null;
		}
		$today = new DateTime( current_time( 'Y-m-d' ) );
		$d     = new DateTime( $due );
		$diff  = (int) $today->diff( $d )->format( '%r%a' );
		return $diff;
	}

	/**
	 * Status efektif: active | warning | overdue | suspended.
	 * overdue = sudah lewat jatuh tempo tapi masih dalam masa tenggang (situs tetap tampil).
	 */
	public static function effective( $s ) {
		$mode = isset( $s['mode'] ) ? $s['mode'] : 'auto';
		if ( 'suspend' === $mode ) {
			return 'suspended';
		}
		if ( 'active' === $mode ) {
			return 'active';
		}
		$days = self::days_left( isset( $s['due'] ) ? $s['due'] : '' );
		if ( null === $days ) {
			return 'active';
		}
		$grace = isset( $s['grace'] ) ? (int) $s['grace'] : 7;
		$warn  = isset( $s['warn'] ) ? (int) $s['warn'] : 14;
		if ( $days < -$grace ) {
			return 'suspended';
		}
		if ( $days < 0 ) {
			return 'overdue';
		}
		if ( $days <= $warn ) {
			return 'warning';
		}
		return 'active';
	}

	public static function suspend_date( $s ) {
		if ( empty( $s['due'] ) ) {
			return '';
		}
		$grace = isset( $s['grace'] ) ? (int) $s['grace'] : 7;
		$d     = new DateTime( $s['due'] );
		$d->modify( '+' . ( $grace + 1 ) . ' days' );
		return $d->format( 'Y-m-d' );
	}

	public static function fmt_date( $ymd ) {
		if ( ! $ymd ) {
			return '–';
		}
		return date_i18n( 'j F Y', strtotime( $ymd . ' 12:00:00' ) );
	}

	public static function connection_code( $id, $s ) {
		$data = array(
			'h' => rest_url( 'txsl/v1/status' ),
			'i' => $id,
			'k' => $s['key'],
		);
		return 'TXSL1.' . base64_encode( wp_json_encode( $data ) );
	}

	/* ------------------------------------------------------------------ REST */

	public static function rest() {
		register_rest_route(
			'txsl/v1',
			'/status',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_status' ),
			)
		);
	}

	public static function rest_status( $req ) {
		$id  = sanitize_key( (string) $req->get_param( 'id' ) );
		$t   = (int) $req->get_param( 't' );
		$sig = (string) $req->get_param( 'sig' );

		$sites = self::sites();
		if ( ! $id || ! isset( $sites[ $id ] ) ) {
			return new WP_REST_Response( array( 'error' => 'unknown_site' ), 404 );
		}
		$s = $sites[ $id ];

		if ( abs( time() - $t ) > 900 ) {
			return new WP_REST_Response( array( 'error' => 'clock_skew', 'server_time' => time() ), 400 );
		}
		$expect = hash_hmac( 'sha256', $id . '|' . $t, $s['key'] );
		if ( ! hash_equals( $expect, $sig ) ) {
			return new WP_REST_Response( array( 'error' => 'bad_signature' ), 403 );
		}

		// Catat cek-in.
		$sites[ $id ]['last_seen'] = time();
		$sites[ $id ]['last_url']  = esc_url_raw( (string) $req->get_param( 'site_url' ) );
		$sites[ $id ]['last_wp']   = sanitize_text_field( (string) $req->get_param( 'wp' ) );
		$sites[ $id ]['last_ver']  = sanitize_text_field( (string) $req->get_param( 'ver' ) );
		self::put_sites( $sites );

		$set    = self::settings();
		$status = self::effective( $s );
		$repl   = array(
			'{due}'          => self::fmt_date( isset( $s['due'] ) ? $s['due'] : '' ),
			'{suspend_date}' => self::fmt_date( self::suspend_date( $s ) ),
			'{client}'       => isset( $s['client'] ) ? $s['client'] : '',
		);

		$message = '';
		if ( 'suspended' === $status ) {
			$message = ! empty( $s['msg'] ) ? $s['msg'] : $set['msg_suspend'];
		} elseif ( 'overdue' === $status ) {
			$message = $set['msg_overdue'];
		} elseif ( 'warning' === $status ) {
			$message = $set['msg_warning'];
		}
		$message = strtr( $message, $repl );

		$payload = wp_json_encode(
			array(
				'id'      => $id,
				'status'  => $status,
				'due'     => isset( $s['due'] ) ? $s['due'] : '',
				'days'    => self::days_left( isset( $s['due'] ) ? $s['due'] : '' ),
				'message' => $message,
				'contact' => ! empty( $s['contact'] ) ? $s['contact'] : $set['contact'],
				'ts'      => time(),
			)
		);

		return new WP_REST_Response(
			array(
				'payload' => $payload,
				'sig'     => hash_hmac( 'sha256', $payload, $s['key'] ),
			),
			200
		);
	}

	/* ------------------------------------------------------------------ admin */

	public static function menu() {
		add_menu_page(
			'Status Layanan',
			'Status Layanan',
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'page' ),
			'dashicons-lock',
			80
		);
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'txslp_save' );

		$sites = self::sites();
		$id    = sanitize_key( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : '' );
		$new   = ! $id || ! isset( $sites[ $id ] );
		if ( $new ) {
			$id = strtolower( wp_generate_password( 10, false, false ) );
			while ( isset( $sites[ $id ] ) ) {
				$id = strtolower( wp_generate_password( 10, false, false ) );
			}
			$sites[ $id ] = array(
				'key'     => wp_generate_password( 48, false, false ),
				'created' => time(),
			);
		}

		$p    = wp_unslash( $_POST );
		$mode = isset( $p['mode'] ) && in_array( $p['mode'], array( 'auto', 'active', 'suspend' ), true ) ? $p['mode'] : 'auto';
		$due  = isset( $p['due'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $p['due'] ) ? $p['due'] : '';

		$sites[ $id ] = array_merge(
			$sites[ $id ],
			array(
				'client'  => sanitize_text_field( isset( $p['client'] ) ? $p['client'] : '' ),
				'domain'  => sanitize_text_field( isset( $p['domain'] ) ? $p['domain'] : '' ),
				'contact' => sanitize_text_field( isset( $p['contact'] ) ? $p['contact'] : '' ),
				'due'     => $due,
				'price'   => sanitize_text_field( isset( $p['price'] ) ? $p['price'] : '' ),
				'warn'    => max( 0, (int) ( isset( $p['warn'] ) ? $p['warn'] : 14 ) ),
				'grace'   => max( 0, (int) ( isset( $p['grace'] ) ? $p['grace'] : 7 ) ),
				'mode'    => $mode,
				'msg'     => sanitize_textarea_field( isset( $p['msg'] ) ? $p['msg'] : '' ),
				'notes'   => sanitize_textarea_field( isset( $p['notes'] ) ? $p['notes'] : '' ),
			)
		);
		self::put_sites( $sites );
		self::back( array( 'edit' => $id, 'msg' => $new ? 'created' : 'saved' ) );
	}

	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		$id = sanitize_key( isset( $_GET['id'] ) ? wp_unslash( $_GET['id'] ) : '' );
		$do = sanitize_key( isset( $_GET['do'] ) ? wp_unslash( $_GET['do'] ) : '' );
		check_admin_referer( 'txslp_' . $do . '_' . $id );

		$sites = self::sites();
		if ( ! isset( $sites[ $id ] ) ) {
			self::back( array( 'msg' => 'notfound' ) );
		}

		switch ( $do ) {
			case 'paid': // Lunas: jatuh tempo +1 tahun, kembali ke mode otomatis.
				$base = ! empty( $sites[ $id ]['due'] ) ? $sites[ $id ]['due'] : current_time( 'Y-m-d' );
				$d    = new DateTime( $base );
				$d->modify( '+1 year' );
				$sites[ $id ]['due']       = $d->format( 'Y-m-d' );
				$sites[ $id ]['mode']      = 'auto';
				$sites[ $id ]['last_paid'] = current_time( 'Y-m-d' );
				$msg                       = 'paid';
				break;
			case 'suspend':
				$sites[ $id ]['mode'] = 'suspend';
				$msg                  = 'suspended';
				break;
			case 'activate':
				$sites[ $id ]['mode'] = 'active';
				$msg                  = 'activated';
				break;
			case 'auto':
				$sites[ $id ]['mode'] = 'auto';
				$msg                  = 'auto';
				break;
			case 'rekey':
				$sites[ $id ]['key'] = wp_generate_password( 48, false, false );
				$msg                 = 'rekeyed';
				self::put_sites( $sites );
				self::back( array( 'edit' => $id, 'msg' => $msg ) );
				break;
			case 'delete':
				unset( $sites[ $id ] );
				$msg = 'deleted';
				break;
			default:
				self::back();
		}
		self::put_sites( $sites );
		self::back( array( 'msg' => $msg ) );
	}

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'txslp_settings' );
		$p = wp_unslash( $_POST );
		update_option(
			self::SET,
			array(
				'contact'     => sanitize_text_field( isset( $p['contact'] ) ? $p['contact'] : '' ),
				'msg_suspend' => sanitize_textarea_field( isset( $p['msg_suspend'] ) ? $p['msg_suspend'] : '' ),
				'msg_warning' => sanitize_textarea_field( isset( $p['msg_warning'] ) ? $p['msg_warning'] : '' ),
				'msg_overdue' => sanitize_textarea_field( isset( $p['msg_overdue'] ) ? $p['msg_overdue'] : '' ),
			),
			false
		);
		self::back( array( 'view' => 'settings', 'msg' => 'settings' ) );
	}

	private static function action_url( $id, $do ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=txslp_action&do=' . $do . '&id=' . $id ),
			'txslp_' . $do . '_' . $id
		);
	}

	private static function badge( $status ) {
		$map = array(
			'active'    => array( '#1a7f37', '#e6f4ea', 'Aktif' ),
			'warning'   => array( '#9a6700', '#fff8c5', 'Segera jatuh tempo' ),
			'overdue'   => array( '#bc4c00', '#fff1e5', 'Lewat jatuh tempo' ),
			'suspended' => array( '#cf222e', '#ffebe9', 'Ditangguhkan' ),
		);
		$m = isset( $map[ $status ] ) ? $map[ $status ] : $map['active'];
		return sprintf(
			'<span style="display:inline-block;padding:2px 10px;border-radius:999px;font-weight:600;font-size:12px;color:%s;background:%s">%s</span>',
			esc_attr( $m[0] ),
			esc_attr( $m[1] ),
			esc_html( $m[2] )
		);
	}

	private static function notice() {
		$msgs = array(
			'created'   => 'Klien ditambahkan. Salin kode koneksi di bawah ke plugin Status Layanan di website klien.',
			'saved'     => 'Perubahan disimpan.',
			'paid'      => 'Ditandai lunas — jatuh tempo dimajukan 1 tahun dan mode kembali otomatis.',
			'suspended' => 'Website ditangguhkan. Website klien akan terkunci saat cek berikutnya (maks. ±1 jam, atau langsung jika klien menekan "Cek sekarang").',
			'activated' => 'Website dipaksa aktif (jatuh tempo diabaikan).',
			'auto'      => 'Mode dikembalikan ke otomatis (mengikuti jatuh tempo).',
			'rekeyed'   => 'Kunci baru dibuat. Kode koneksi lama tidak berlaku lagi — pasang kode baru di website klien.',
			'deleted'   => 'Klien dihapus.',
			'settings'  => 'Pengaturan disimpan.',
			'notfound'  => 'Klien tidak ditemukan.',
		);
		$k = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		if ( isset( $msgs[ $k ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $msgs[ $k ] ) );
		}
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$base = admin_url( 'admin.php?page=' . self::SLUG );

		echo '<div class="wrap"><h1 class="wp-heading-inline">Status Layanan</h1> ';
		printf( '<a class="page-title-action" href="%s">Tambah klien</a> ', esc_url( add_query_arg( 'edit', 'new', $base ) ) );
		printf( '<a class="page-title-action" href="%s">Pengaturan</a>', esc_url( add_query_arg( 'view', 'settings', $base ) ) );
		echo '<hr class="wp-header-end">';
		self::notice();

		if ( 'settings' === $view ) {
			self::page_settings();
		} elseif ( $edit ) {
			self::page_edit( $edit );
		} else {
			self::page_list();
		}
		echo '</div>';
	}

	private static function page_list() {
		$sites = self::sites();
		$base  = admin_url( 'admin.php?page=' . self::SLUG );

		$count = array( 'active' => 0, 'warning' => 0, 'overdue' => 0, 'suspended' => 0 );
		foreach ( $sites as $s ) {
			$count[ self::effective( $s ) ]++;
		}
		printf(
			'<p>%d klien &nbsp;·&nbsp; %s %d &nbsp; %s %d &nbsp; %s %d &nbsp; %s %d</p>',
			count( $sites ),
			self::badge( 'active' ),
			$count['active'],
			self::badge( 'warning' ),
			$count['warning'],
			self::badge( 'overdue' ),
			$count['overdue'],
			self::badge( 'suspended' ),
			$count['suspended']
		);

		if ( ! $sites ) {
			echo '<p>Belum ada klien. Klik <strong>Tambah klien</strong> untuk mulai.</p>';
			return;
		}

		uasort(
			$sites,
			function ( $a, $b ) {
				return strcmp( isset( $a['due'] ) && $a['due'] ? $a['due'] : '9999', isset( $b['due'] ) && $b['due'] ? $b['due'] : '9999' );
			}
		);

		echo '<table class="widefat striped" style="margin-top:12px"><thead><tr>';
		echo '<th>Klien / Domain</th><th>Status</th><th>Jatuh tempo</th><th>Mode</th><th>Cek terakhir</th><th>Aksi</th>';
		echo '</tr></thead><tbody>';

		foreach ( $sites as $id => $s ) {
			$st   = self::effective( $s );
			$days = self::days_left( isset( $s['due'] ) ? $s['due'] : '' );
			$mode = isset( $s['mode'] ) ? $s['mode'] : 'auto';
			$mode_label = array(
				'auto'    => 'Otomatis',
				'active'  => 'Paksa aktif',
				'suspend' => 'Paksa tangguh',
			);

			$days_txt = '';
			if ( null !== $days ) {
				$days_txt = $days >= 0 ? sprintf( '%d hari lagi', $days ) : sprintf( 'lewat %d hari', -$days );
			}

			$seen = ! empty( $s['last_seen'] ) ? human_time_diff( $s['last_seen'] ) . ' lalu' : '<em>belum pernah</em>';
			$stale = ! empty( $s['last_seen'] ) && ( time() - $s['last_seen'] > 2 * DAY_IN_SECONDS );

			$mismatch = '';
			if ( ! empty( $s['last_url'] ) && ! empty( $s['domain'] ) ) {
				$host = wp_parse_url( $s['last_url'], PHP_URL_HOST );
				$want = preg_replace( '#^https?://#', '', rtrim( $s['domain'], '/' ) );
				if ( $host && 0 !== strcasecmp( preg_replace( '/^www\./', '', $host ), preg_replace( '/^www\./', '', $want ) ) ) {
					$mismatch = '<br><span style="color:#cf222e">⚠ Kode dipakai di ' . esc_html( $host ) . '</span>';
				}
			}

			echo '<tr>';
			printf(
				'<td><strong><a href="%s">%s</a></strong><br><span style="color:#666">%s</span>%s</td>',
				esc_url( add_query_arg( 'edit', $id, $base ) ),
				esc_html( $s['client'] ? $s['client'] : '(tanpa nama)' ),
				esc_html( $s['domain'] ),
				$mismatch // phpcs:ignore -- sudah di-escape.
			);
			echo '<td>' . self::badge( $st ) . '</td>'; // phpcs:ignore
			printf( '<td>%s<br><span style="color:#666">%s</span></td>', esc_html( self::fmt_date( $s['due'] ) ), esc_html( $days_txt ) );
			printf( '<td>%s</td>', esc_html( $mode_label[ $mode ] ) );
			printf( '<td%s>%s</td>', $stale ? ' style="color:#bc4c00"' : '', wp_kses_post( $seen ) );

			echo '<td>';
			printf( '<a class="button button-small button-primary" href="%s" onclick="return confirm(\'Tandai lunas dan majukan jatuh tempo 1 tahun?\')">Lunas +1 th</a> ', esc_url( self::action_url( $id, 'paid' ) ) );
			if ( 'suspended' === $st ) {
				printf( '<a class="button button-small" href="%s">Buka</a> ', esc_url( self::action_url( $id, 'activate' ) ) );
			} else {
				printf( '<a class="button button-small" href="%s" onclick="return confirm(\'Tangguhkan website ini sekarang?\')">Tangguhkan</a> ', esc_url( self::action_url( $id, 'suspend' ) ) );
			}
			if ( 'auto' !== $mode ) {
				printf( '<a class="button button-small" href="%s">Otomatis</a>', esc_url( self::action_url( $id, 'auto' ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p style="color:#666">Mode <strong>Otomatis</strong>: status mengikuti jatuh tempo (peringatan → masa tenggang → ditangguhkan). <strong>Paksa aktif</strong> / <strong>Paksa tangguh</strong> mengabaikan jatuh tempo. Website klien mengecek status setiap ±1 jam.</p>';
	}

	private static function page_edit( $id ) {
		$sites = self::sites();
		$is_new = ( 'new' === $id || ! isset( $sites[ $id ] ) );
		$s = $is_new ? array() : $sites[ $id ];
		$g = function ( $k, $d = '' ) use ( $s ) {
			return isset( $s[ $k ] ) ? $s[ $k ] : $d;
		};
		$base = admin_url( 'admin.php?page=' . self::SLUG );

		printf( '<p><a href="%s">&larr; Kembali ke daftar</a></p>', esc_url( $base ) );
		echo '<h2>' . ( $is_new ? 'Tambah klien' : 'Edit: ' . esc_html( $g( 'client' ) ) . ' ' . self::badge( self::effective( $s ) ) ) . '</h2>'; // phpcs:ignore

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'txslp_save' );
		echo '<input type="hidden" name="action" value="txslp_save">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $is_new ? '' : $id ) . '">';
		echo '<table class="form-table" role="presentation">';

		$row = function ( $label, $html, $help = '' ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html; // phpcs:ignore
			if ( $help ) {
				echo '<p class="description">' . esc_html( $help ) . '</p>';
			}
			echo '</td></tr>';
		};

		$row( 'Nama klien', '<input name="client" class="regular-text" required value="' . esc_attr( $g( 'client' ) ) . '">' );
		$row( 'Domain', '<input name="domain" class="regular-text" placeholder="contoh.com" value="' . esc_attr( $g( 'domain' ) ) . '">', 'Dipakai untuk mendeteksi bila kode koneksi dipasang di domain lain.' );
		$row( 'Jatuh tempo', '<input type="date" name="due" value="' . esc_attr( $g( 'due' ) ) . '">', 'Kosongkan bila tidak ada kontrak berjangka (selalu aktif dalam mode otomatis).' );
		$row( 'Biaya perpanjangan', '<input name="price" class="regular-text" placeholder="Rp 1.500.000 / tahun" value="' . esc_attr( $g( 'price' ) ) . '">', 'Catatan untuk Anda, tidak ditampilkan ke klien.' );
		$row( 'Peringatan (hari)', '<input type="number" min="0" name="warn" class="small-text" value="' . esc_attr( $g( 'warn', 14 ) ) . '"> hari sebelum jatuh tempo', 'Admin website klien melihat pemberitahuan kuning di dashboard.' );
		$row( 'Masa tenggang (hari)', '<input type="number" min="0" name="grace" class="small-text" value="' . esc_attr( $g( 'grace', 7 ) ) . '"> hari setelah jatuh tempo', 'Setelah masa ini lewat, website otomatis ditangguhkan.' );

		$mode = $g( 'mode', 'auto' );
		$opts = '';
		foreach ( array( 'auto' => 'Otomatis (ikuti jatuh tempo)', 'active' => 'Paksa aktif', 'suspend' => 'Paksa tangguhkan sekarang' ) as $k => $l ) {
			$opts .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $mode, $k, false ), esc_html( $l ) );
		}
		$row( 'Mode', '<select name="mode">' . $opts . '</select>' );
		$row( 'Kontak di halaman penangguhan', '<input name="contact" class="regular-text" placeholder="WhatsApp 0812-xxxx-xxxx" value="' . esc_attr( $g( 'contact' ) ) . '">', 'Kosongkan untuk memakai kontak default di Pengaturan.' );
		$row( 'Pesan penangguhan khusus', '<textarea name="msg" rows="3" class="large-text">' . esc_textarea( $g( 'msg' ) ) . '</textarea>', 'Kosongkan untuk memakai pesan default. Tetap sopan — pesan ini dilihat pengunjung umum.' );
		$row( 'Catatan internal', '<textarea name="notes" rows="3" class="large-text">' . esc_textarea( $g( 'notes' ) ) . '</textarea>' );

		echo '</table>';
		submit_button( $is_new ? 'Tambah klien' : 'Simpan perubahan' );
		echo '</form>';

		if ( $is_new ) {
			return;
		}

		$code = self::connection_code( $id, $s );
		echo '<hr><h2>Kode koneksi</h2>';
		echo '<p>Tempel kode ini di <strong>Settings → Status Layanan</strong> pada website klien.</p>';
		printf(
			'<textarea readonly rows="3" class="large-text code" id="txslp-code" onclick="this.select()">%s</textarea>',
			esc_textarea( $code )
		);
		echo '<p><button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById(\'txslp-code\').value);this.textContent=\'Tersalin ✓\'">Salin kode</button></p>';

		echo '<h3>Info cek-in terakhir</h3><ul>';
		printf( '<li>Waktu: %s</li>', ! empty( $s['last_seen'] ) ? esc_html( date_i18n( 'j F Y H:i', $s['last_seen'] + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) ) : 'belum pernah' );
		printf( '<li>URL: %s</li>', ! empty( $s['last_url'] ) ? esc_html( $s['last_url'] ) : '–' );
		printf( '<li>WordPress: %s · Plugin: %s</li>', esc_html( $g( 'last_wp', '–' ) ), esc_html( $g( 'last_ver', '–' ) ) );
		if ( $g( 'last_paid' ) ) {
			printf( '<li>Terakhir ditandai lunas: %s</li>', esc_html( self::fmt_date( $g( 'last_paid' ) ) ) );
		}
		echo '</ul>';

		echo '<h3>Aksi lain</h3><p>';
		printf( '<a class="button" href="%s" onclick="return confirm(\'Buat kunci baru? Kode koneksi lama akan berhenti bekerja.\')">Buat ulang kunci</a> ', esc_url( self::action_url( $id, 'rekey' ) ) );
		printf( '<a class="button button-link-delete" href="%s" onclick="return confirm(\'Hapus klien ini dari panel? Website klien akan tetap pada status terakhirnya.\')">Hapus klien</a>', esc_url( self::action_url( $id, 'delete' ) ) );
		echo '</p>';
	}

	private static function page_settings() {
		$set = self::settings();
		echo '<h2>Pengaturan default</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'txslp_settings' );
		echo '<input type="hidden" name="action" value="txslp_settings"><table class="form-table" role="presentation">';
		printf( '<tr><th>Kontak default</th><td><input name="contact" class="regular-text" placeholder="WhatsApp 0812-xxxx-xxxx" value="%s"></td></tr>', esc_attr( $set['contact'] ) );
		printf( '<tr><th>Pesan penangguhan</th><td><textarea name="msg_suspend" rows="3" class="large-text">%s</textarea><p class="description">Tampil ke pengunjung saat website ditangguhkan.</p></td></tr>', esc_textarea( $set['msg_suspend'] ) );
		printf( '<tr><th>Pesan peringatan</th><td><textarea name="msg_warning" rows="3" class="large-text">%s</textarea><p class="description">Hanya terlihat oleh admin website klien di dashboard.</p></td></tr>', esc_textarea( $set['msg_warning'] ) );
		printf( '<tr><th>Pesan lewat jatuh tempo</th><td><textarea name="msg_overdue" rows="3" class="large-text">%s</textarea><p class="description">Hanya terlihat oleh admin website klien di dashboard.</p></td></tr>', esc_textarea( $set['msg_overdue'] ) );
		echo '</table><p class="description">Variabel: <code>{due}</code> tanggal jatuh tempo, <code>{suspend_date}</code> tanggal penangguhan, <code>{client}</code> nama klien.</p>';
		submit_button( 'Simpan pengaturan' );
		echo '</form>';
	}
}

TXSL_Panel::init();
