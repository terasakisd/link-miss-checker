<?php
/**
 * 「WPxAI で確かめる」: リンクが開けるかの確認を、取り次ぎのサイト経由で社内の WPxAI（本物のChrome）に任せる。
 *
 * このサーバーから「Chromeのふり」をして開くと、bot対策のあるサイトで開けるリンクまでエラーになるため。
 * WPxAI は社内にあり外からは届かないので、公開中の自社サイト（取り次ぎ）に預け、WPxAI が取りに来る。
 *
 * 流れ（エディタの更新前チェック。週次巡回と LMC_Checker::check_content の既存の動きは変えない）:
 *  1. 形の誤り（末尾欠け・パラメータ重複・旧スラッグ等）は、これまでどおりこのサーバーで判定
 *  2. アクセス確認が必要なURLを取り次ぎに預け、エディタが数秒おきに結果を取りに来る（1回のリクエストを長く握らない）
 *  3. はっきり開けないリンク（404・ドメインなし・証明書の問題等）はエラー、「終了の可能性」は警告
 *  4. 上限（WAIT_LIMIT秒）までに決まらなかったリンクは、何も出さずに通す
 *  5. 取り次ぎや WPxAI が使えないときは、これまでどおり、このサーバーで確かめる（1.30 までと同じ動きに戻る。
 *     取り次ぎに届かないサイトや、取り次ぎが止まっている間も、アクセス確認が抜けない）
 *
 * 取り次ぎは「確認の受け付け」を止められる。その指示（このサーバーで確かめる／形の誤りだけ）は
 * 返事に入ってくるので、短い時間だけ覚えて従う（毎回の保存で取り次ぎを待たない）。
 *
 * このサイトが本物であることは、合言葉で確かめてもらう（サイトごとの鍵を配らずに済ませるため）:
 *  このサイトが1回きりの合言葉を作って取り次ぎへ送る → 取り次ぎが、このサイトの公開の入口
 *  （REST /lmc/v1/relay-verify、だめなら admin-ajax）へ確かめに来る → このサイトは、自分が出した合言葉で、
 *  自分あての確認のときだけ、証拠（合言葉とサイトの名前から作る値）を返す → 合っていれば、短い時間だけ有効な札が返る。
 *  確かめに来る入口の場所は取り次ぎが決める（このサイトのURLの直下の、決まった形だけ）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LMC_Relay {

	/** 取り次ぎの既定のURL。設定画面、または wp-config.php の定数 LMC_RELAY_URL で上書きできる。 */
	const DEFAULT_URL = 'https://southerndia.co.jp/column';

	const OPTION_STATUS = 'lmc_relay_status';

	/** エディタで結果を待つ上限（秒）と、結果を取りに行く間隔（ミリ秒）。 */
	const WAIT_LIMIT = 40;
	const POLL_MS    = 2000;

	/** 取り次ぎへのリクエストのタイムアウト（秒）。落ちていても保存を長く待たせない。 */
	const TIMEOUT       = 4;
	const HELLO_TIMEOUT = 5;

	/** 1回に預けるURLの上限（取り次ぎの上限と同じ）と、URLの長さの上限。 */
	const MAX_URLS      = 200;
	const MAX_URL_CHARS = 2000;

	/** 合言葉の確認で返す証拠の前置き（取り次ぎの WPXAI_Relay_Auth::PROOF_PREFIX と同じ値）。 */
	const PROOF_PREFIX = 'wpxai-relay-verify-v1';

	/** 取り次ぎが確かめに来られる入口の形（サイトのURLの直下。取り次ぎの VERIFY_REST_FORMS と同じ）。 */
	const VERIFY_REST_FORMS = array(
		'/wp-json/lmc/v1/relay-verify',
		'/?rest_route=/lmc/v1/relay-verify',
		'/index.php?rest_route=/lmc/v1/relay-verify',
		'/index.php/wp-json/lmc/v1/relay-verify',
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// RESTがWAF等でブロックされるサイト向けのフォールバック経路（取り次ぎはログインしていない）。
		add_action( 'wp_ajax_nopriv_lmc_relay_verify', array( __CLASS__, 'handle_verify_ajax' ) );
		add_action( 'wp_ajax_lmc_relay_verify', array( __CLASS__, 'handle_verify_ajax' ) );
		add_action( 'admin_post_lmc_relay_test', array( __CLASS__, 'handle_test' ) );
	}

	/* ---------- 設定 ---------- */

	/**
	 * 「WPxAI で確かめる」が選ばれているか。
	 */
	public static function enabled() {
		return 'wpxai' === LMC_Settings::get( 'http_check_mode' );
	}

	/**
	 * 取り次ぎのURLが wp-config.php の定数で固定されているか。
	 */
	public static function url_locked() {
		return defined( 'LMC_RELAY_URL' ) && '' !== (string) LMC_RELAY_URL;
	}

	/**
	 * 取り次ぎのURL（末尾のスラッシュなし）。優先順: wp-config.php の定数 → 設定画面 → 既定。
	 */
	public static function url() {
		if ( self::url_locked() ) {
			return untrailingslashit( (string) LMC_RELAY_URL );
		}
		$saved = self::clean_url( (string) LMC_Settings::get( 'relay_url' ) );
		return '' !== $saved ? $saved : self::DEFAULT_URL;
	}

	/**
	 * 設定画面で入力された取り次ぎのURLを整える。https 以外は受け付けない（合言葉と札を平文で流さない）。
	 */
	public static function clean_url( $url ) {
		$url = untrailingslashit( esc_url_raw( trim( (string) $url ), array( 'https' ) ) );
		return ( '' !== $url && wp_parse_url( $url, PHP_URL_HOST ) ) ? $url : '';
	}

	/* ---------- 合言葉の確認に答える入口 ---------- */

	public static function register_routes() {
		// 取り次ぎが合言葉を確かめに来る。合言葉を知らない相手には何も教えないので公開可。
		register_rest_route( 'lmc/v1', '/relay-verify', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'handle_verify' ),
		) );
	}

	public static function handle_verify( WP_REST_Request $request ) {
		return rest_ensure_response( self::answer_challenge( $request->get_param( 'challenge' ), $request->get_param( 'site' ) ) );
	}

	public static function handle_verify_ajax() {
		// phpcs:disable WordPress.Security.NonceVerification
		$challenge = isset( $_POST['challenge'] ) ? wp_unslash( $_POST['challenge'] ) : '';
		$site      = isset( $_POST['site'] ) ? wp_unslash( $_POST['site'] ) : '';
		// phpcs:enable
		wp_send_json( self::answer_challenge( $challenge, $site ) );
	}

	private static function challenge_key( $challenge ) {
		return 'lmc_relay_ch_' . md5( $challenge );
	}

	/**
	 * URLの、方式://ホスト[:ポート]（小文字。既定のポートは書かない）。読めなければ空。
	 */
	private static function origin_of( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			$port = 0;
		}
		return $scheme . '://' . strtolower( $parts['host'] ) . ( $port ? ':' . $port : '' );
	}

	/**
	 * このサイトの名前（取り次ぎと同じそろえ方: 方式://ホスト[:ポート]/パス。末尾のスラッシュなし）。
	 */
	public static function site_name() {
		$origin = self::origin_of( home_url() );
		if ( '' === $origin ) {
			return '';
		}
		return $origin . rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	}

	/**
	 * 合言葉の確認に答える。このサイトが出した合言葉で、このサイトあての確認のときだけ、証拠を返す。
	 * 合言葉は1回きり（答えたら消す）。証拠は「この入口が答えた」ことを示す値で、
	 * 何にでも ok を返すだけの入口や、送られた値をそのまま返す入口では作れない。
	 */
	private static function answer_challenge( $challenge, $site ) {
		// why は、取り次ぎの設定画面に出す理由（合言葉を知らない相手に、新しく教えることはない）。
		if ( ! is_string( $challenge ) || ! preg_match( '/^[a-f0-9]{64}$/', $challenge ) ) {
			return array( 'ok' => false, 'why' => 'format' );
		}
		// 同じホストの別のサイトの確認には答えない。
		$name = self::site_name();
		if ( '' === $name || ! is_string( $site ) || ! hash_equals( $name, $site ) ) {
			return array( 'ok' => false, 'why' => 'site' );
		}
		$key   = self::challenge_key( $challenge );
		$saved = get_transient( $key );
		if ( ! is_string( $saved ) || ! hash_equals( $saved, $challenge ) ) {
			return array( 'ok' => false, 'why' => 'challenge' );
		}
		delete_transient( $key );
		return array(
			'ok'    => true,
			'proof' => hash( 'sha256', self::PROOF_PREFIX . "\n" . $challenge . "\n" . $name ),
		);
	}

	/* ---------- 取り次ぎとの通信 ---------- */

	/**
	 * 取り次ぎの入口を呼ぶ。応答は必ず配列（ok が false のときは error に理由の名前）。
	 */
	private static function request( $route, $body, $timeout ) {
		$response = wp_remote_post( self::url() . '/wp-json/wpxai-relay/v1/' . $route, array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'link-miss-checker/' . LMC_VERSION,
			'headers'     => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'        => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'error' => 'unreachable' );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['ok'] ) || ( ! $data['ok'] && empty( $data['error'] ) ) ) {
			// 取り次ぎのプラグインが入っていない（404）、WAFのページが返った、など。
			return array( 'ok' => false, 'error' => 'bad_response', 'http' => (int) wp_remote_retrieve_response_code( $response ) );
		}
		return $data;
	}

	/** 取り次ぎのURLごとに覚える（URLを変えたら、前の札や指示は使わない）。 */
	private static function cache_key( $name ) {
		return 'lmc_relay_' . $name . '_' . substr( md5( self::url() ), 0, 12 );
	}

	/**
	 * 取り次ぎに名乗るときの、このサイトのURL。
	 */
	private static function site_param() {
		$name = self::site_name();
		return '' !== $name ? $name : untrailingslashit( home_url() );
	}

	/**
	 * 合言葉の確認をして、札をもらう。
	 */
	private static function hello() {
		$challenge = bin2hex( random_bytes( 32 ) );
		set_transient( self::challenge_key( $challenge ), $challenge, MINUTE_IN_SECONDS );

		// 確かめに来てもらう入口。取り次ぎは、このサイトのURLの直下の決まった形しか受け付けないので、
		// このサイトのRESTのURLがその形のどれかなら、それを伝える。どれでもなければ（RESTの接頭辞を
		// 変えているサイトなど）、どのサイトでも届く ?rest_route= の形にする。
		$site   = self::site_param();
		$home   = untrailingslashit( home_url() );
		$actual = rest_url( 'lmc/v1/relay-verify' );
		$form   = self::VERIFY_REST_FORMS[1];
		foreach ( self::VERIFY_REST_FORMS as $candidate ) {
			if ( $actual === $home . $candidate ) {
				$form = $candidate;
				break;
			}
		}
		$verify = array( 'rest' => $site . $form );
		// admin-ajax は、WordPress の本体がある場所。サイトアドレスの直下とは限らない（アドレスは直下、本体は /html など。
		// そういうサイトでは、直下の REST が、同じホストの別の WordPress に届くことがある）。同じホストのときだけ伝える。
		$ajax = admin_url( 'admin-ajax.php' );
		if ( $ajax === $home . '/wp-admin/admin-ajax.php' ) {
			$verify['ajax'] = $site . '/wp-admin/admin-ajax.php';
		} else {
			$origin = preg_match( '#^https?://[^/]+#', $site, $m ) ? $m[0] : '';
			$path   = (string) wp_parse_url( $ajax, PHP_URL_PATH );
			$tail   = '/wp-admin/admin-ajax.php';
			if ( '' !== $origin && self::origin_of( $ajax ) === $origin && substr( $path, -strlen( $tail ) ) === $tail ) {
				$verify['ajax'] = $origin . $path;
			}
		}

		$data = self::request( 'hello', array(
			'site'      => $site,
			'challenge' => $challenge,
			'verify'    => $verify,
		), self::HELLO_TIMEOUT );

		delete_transient( self::challenge_key( $challenge ) );

		if ( ! empty( $data['ok'] ) && ! empty( $data['token'] ) && is_string( $data['token'] ) ) {
			$ttl = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : HOUR_IN_SECONDS;
			set_transient( self::cache_key( 'token' ), $data['token'], max( 60, min( DAY_IN_SECONDS, $ttl ) - 60 ) );
		}
		return $data;
	}

	/**
	 * 札を付けて取り次ぎの入口を呼ぶ。札がない／無効になっていたら、合言葉の確認からやり直す（1回だけ）。
	 */
	private static function call( $route, $body ) {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$token = get_transient( self::cache_key( 'token' ) );
			if ( ! is_string( $token ) || '' === $token ) {
				$hello = self::hello();
				if ( empty( $hello['ok'] ) || empty( $hello['token'] ) ) {
					return $hello;
				}
				$token = (string) $hello['token'];
			}
			$data = self::request( $route, array_merge( array( 'site' => self::site_param(), 'token' => $token ), $body ), self::TIMEOUT );
			if ( ! empty( $data['ok'] ) || 'bad_token' !== ( $data['error'] ?? '' ) ) {
				return $data;
			}
			delete_transient( self::cache_key( 'token' ) );
		}
		return $data;
	}

	/* ---------- 取り次ぎの指示と、失敗の記録 ---------- */

	/**
	 * いま取り次ぎへ行かない理由があれば返す（mode: server=このサーバーで確かめる / static=形の誤りだけ）。
	 *
	 * @return array{mode: string, reason: string}|null
	 */
	private static function hold() {
		$hold = get_transient( self::cache_key( 'hold' ) );
		return ( is_array( $hold ) && isset( $hold['mode'] ) ) ? $hold : null;
	}

	/**
	 * 設定画面に出す状態（最後の成功、最後の失敗と理由、取り次ぎの指示）。
	 */
	public static function status() {
		return wp_parse_args( (array) get_option( self::OPTION_STATUS, array() ), array(
			'ok_at'       => 0,
			'fail_at'     => 0,
			'fail_reason' => '',
			'fail_http'   => 0,
			'fail_detail' => '',
			'fails'       => 0,
			'paused'      => '',
			'paused_why'  => '',
			'paused_at'   => 0,
		) );
	}

	public static function reset() {
		delete_transient( self::cache_key( 'hold' ) );
		delete_transient( self::cache_key( 'token' ) );
	}

	private static function note_ok() {
		$status = self::status();
		// 保存のたびにオプションを書かない（1分に1回まで。失敗からの復帰はすぐ書く）。
		if ( $status['fails'] > 0 || '' !== $status['paused'] || time() - (int) $status['ok_at'] > MINUTE_IN_SECONDS ) {
			$status['ok_at']  = time();
			$status['fails']  = 0;
			$status['paused'] = '';
			update_option( self::OPTION_STATUS, $status, false );
		}
	}

	/**
	 * 取り次ぎが使えなかったときの記録と、しばらく取り次ぎへ行かないための覚え。
	 * 編集する人には何も出さない（設定画面の状態にだけ出す）。
	 *
	 * @param array $data 取り次ぎの応答（ok が false）。
	 * @return string このあとの動き。server=このサーバーで確かめる / static=形の誤りだけ。
	 */
	private static function note_failure( $data ) {
		$error  = (string) ( $data['error'] ?? 'bad_response' );
		$status = self::status();

		// 取り次ぎの指示。失敗ではないので、指示として覚える。
		//  paused      … 受け付けを止めている（mode のとおりにする）
		//  not_allowed … このサイトが取り次ぎに登録されていない（このサーバーで確かめる＝これまでの動き）
		if ( in_array( $error, array( 'paused', 'not_allowed' ), true ) ) {
			$told = (string) ( $data['mode'] ?? '' );
			if ( 'paused' === $error ) {
				$mode = ( 'server' === $told ) ? 'server' : 'static';
			} else {
				$mode = ( 'static' === $told ) ? 'static' : 'server';
			}
			$ttl = max( 30, min( 15 * MINUTE_IN_SECONDS, (int) ( $data['ttl'] ?? 300 ) ) );
			set_transient( self::cache_key( 'hold' ), array( 'mode' => $mode, 'reason' => $error ), $ttl );
			if ( $status['paused'] !== $mode || $status['paused_why'] !== $error ) {
				$status['paused']     = $mode;
				$status['paused_why'] = $error;
				$status['paused_at']  = time();
				update_option( self::OPTION_STATUS, $status, false );
			}
			return $mode;
		}

		$status['fails']       = (int) $status['fails'] + 1;
		$status['fail_at']     = time();
		$status['fail_reason'] = $error;
		$status['fail_http']   = (int) ( $data['http'] ?? 0 );
		$status['fail_detail'] = mb_substr( sanitize_text_field( (string) ( $data['reason'] ?? '' ) ), 0, 200 );
		$status['paused']      = '';
		update_option( self::OPTION_STATUS, $status, false );

		// 取り次ぎや WPxAI が使えない間は、形の誤りだけにはせず、これまでどおり、このサーバーで確かめる
		// （取り次ぎに届かないサイトや、取り次ぎが止まっている間も、アクセス確認が抜けないように）。
		// 取り次ぎへ行かない時間: 取り次ぎがすぐ答えた失敗は短く。このサイトを確かめられない失敗は、サイトの側を
		// 直すまで続くので長く。応答がない失敗は、続いたら数分。
		if ( in_array( $error, array( 'mac_offline', 'rate_limited', 'queue_full' ), true ) ) {
			$seconds = 30;
		} elseif ( 'verify_failed' === $error ) {
			$seconds = 5 * MINUTE_IN_SECONDS;
		} else {
			$seconds = $status['fails'] >= 2 ? 5 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS;
		}
		set_transient( self::cache_key( 'hold' ), array( 'mode' => 'server', 'reason' => $error ), $seconds );
		return 'server';
	}

	/**
	 * 失敗の理由を、設定画面に出す文にする。
	 */
	public static function reason_text( $reason, $http = 0, $detail = '' ) {
		// 取り次ぎが伝えてきた、確かめられなかった理由（例: 403 が返りました）。
		if ( 'verify_failed' === $reason && '' !== (string) $detail ) {
			return '取り次ぎが、このサイトを確かめられませんでした。理由: ' . $detail . '。このサーバーで確かめています。';
		}
		$texts = array(
			'unreachable'   => '取り次ぎに接続できませんでした。',
			'bad_response'  => '取り次ぎから、読めない応答が返りました' . ( $http ? '（HTTP ' . (int) $http . '）' : '' ) . '。',
			'not_allowed'   => 'このサイトは、取り次ぎに登録されていません。',
			'verify_failed' => '取り次ぎが、このサイトを確かめられませんでした。',
			'mac_offline'   => 'WPxAI が動いていません。',
			'rate_limited'  => '取り次ぎの回数の上限を超えました。',
			'queue_full'    => '取り次ぎが混み合っています。',
			'bad_token'     => '取り次ぎの札が無効でした。',
			'lost'          => '取り次ぎから結果を取れませんでした。',
		);
		$text = isset( $texts[ $reason ] ) ? $texts[ $reason ] : '取り次ぎを使えませんでした（' . $reason . '）。';
		// 使えない間は、このサーバーで確かめる（note_failure）。
		return $text . 'このサーバーで確かめています。';
	}

	/* ---------- エディタの更新前チェック ---------- */

	/**
	 * 更新前チェック（取り次ぎ経由）。LMC_Rest::run_check から呼ばれる。
	 *
	 * @param int    $post_id 投稿ID。
	 * @param string $content 本文HTML。
	 * @param int    $offset  エディタが送ってきた位置（続きを頼む仕組みを、結果待ちの繰り返しに使う）。
	 * @param string $job     結果待ちの番号（最初のリクエストでは空）。
	 * @return array|null links / issues / next_offset（/ relay / error）。null なら、このサーバーで確かめる。
	 */
	public static function check( $post_id, $content, $offset, $job ) {
		if ( '' !== $job ) {
			return self::poll( $job, $offset );
		}

		$hold = self::hold();
		if ( $hold && 'server' === $hold['mode'] ) {
			return null;
		}

		// 形の誤りは、このサーバーで判定する。アクセス確認が必要なリンクは http_links に分かれて返る。
		// 除外リストとブラウザ検証リストは使わない（WPxAI は本物のブラウザで確かめるので、すべてのリンクを預ける）。
		$static = LMC_Checker::check_content( $content, array(
			'post_id'      => $post_id,
			'check_http'   => false,
			'no_prefetch'  => true,
			'collect_http' => true,
			'ignore_lists' => true,
		) );

		$state = array(
			'user'    => get_current_user_id(),
			'links'   => (int) $static['links'],
			'issues'  => $static['issues'],
			'pending' => self::with_check_urls( $static['http_links'] ),
			'results' => array(),
			'started' => time(),
			'fails'   => 0,
			'job'     => '',
		);

		$urls = array_slice( array_values( array_unique( array_filter( wp_list_pluck( $state['pending'], 'check_url' ) ) ) ), 0, self::MAX_URLS );
		if ( ! $urls || $hold ) {
			return self::finish( $state );
		}

		// URLの一覧はBase64にして送る。記事内のURLにはどんな文字でも入るため、そのまま本文に並べると
		// 取り次ぎのサーバーのWAFが攻撃とみなして断ることがある。
		$data = self::call( 'checks', array( 'urls_b64' => base64_encode( wp_json_encode( $urls ) ) ) );
		if ( empty( $data['ok'] ) || empty( $data['id'] ) ) {
			// 取り次ぎが使えないとき、「各サイトのサーバーで確かめる」と指示されたときは、このサーバーで確かめる（null）。
			// 「形の誤りだけ」と指示されたときだけ、形の誤りだけで通す。
			return ( 'server' === self::note_failure( $data ) ) ? null : self::finish( $state );
		}
		self::note_ok();

		$state['job'] = (string) $data['id'];
		self::read_items( $state, $data );
		if ( ! empty( $data['done'] ) ) {
			return self::finish( $state );
		}
		return self::wait( $state, self::save_state( $state ), $offset );
	}

	/**
	 * リンクごとに、取り次ぎへ預けるURL（絶対URL・#以降なし）を付ける。預けられないものは空。
	 */
	private static function with_check_urls( $links ) {
		foreach ( $links as $i => $link ) {
			$url = (string) $link['url'];
			if ( 0 === strpos( $url, '/' ) ) {
				$url = home_url( $url ); // サイト内の相対URL。
			}
			$url = preg_replace( '/#.*$/s', '', $url );
			$ok  = preg_match( '#^https?://#i', $url ) && strlen( $url ) <= self::MAX_URL_CHARS;
			$links[ $i ]['check_url'] = $ok ? $url : '';
		}
		return $links;
	}

	private static function state_key( $token ) {
		return 'lmc_relay_job_' . $token;
	}

	private static function save_state( $state, $token = '' ) {
		if ( '' === $token ) {
			$token = bin2hex( random_bytes( 12 ) );
		}
		set_transient( self::state_key( $token ), $state, 5 * MINUTE_IN_SECONDS );
		return $token;
	}

	/**
	 * 取り次ぎの応答から、決まったURLの結果を控える。
	 */
	private static function read_items( &$state, $data ) {
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'done' === ( $item['state'] ?? '' ) && isset( $item['url'] ) ) {
				$state['results'][ (string) $item['url'] ] = array(
					'category'  => (string) ( $item['category'] ?? '' ),
					'code'      => (string) ( $item['code'] ?? '' ),
					'detail'    => (string) ( $item['detail'] ?? '' ),
					'final_url' => (string) ( $item['final_url'] ?? '' ),
					'status'    => (int) ( $item['status'] ?? 0 ),
				);
			}
		}
	}

	/**
	 * 結果を取りに行く（エディタが数秒おきに呼ぶ）。
	 */
	private static function poll( $token, $offset ) {
		$state = preg_match( '/^[a-f0-9]{24}$/', $token ) ? get_transient( self::state_key( $token ) ) : false;
		if ( ! is_array( $state ) || (int) $state['user'] !== get_current_user_id() ) {
			return array( 'error' => 'チェックの途中経過が見つかりません。もう一度更新してください。' );
		}

		$data = self::call( 'checks/results', array( 'id' => $state['job'] ) );
		$late = ( time() - (int) $state['started'] ) >= self::WAIT_LIMIT;

		if ( empty( $data['ok'] ) ) {
			// 途中で取り次ぎが使えなくなった。1回だけ待ち直し、続けて失敗したら、決まった分だけで終える。
			$state['fails']++;
			$told = in_array( $data['error'] ?? '', array( 'paused', 'not_allowed' ), true ); // 取り次ぎの指示
			if ( $state['fails'] < 2 && ! $late && ! $told ) {
				return self::wait( $state, self::save_state( $state, $token ), $offset );
			}
			self::note_failure( $told ? $data : array( 'error' => 'lost' ) );
			delete_transient( self::state_key( $token ) );
			return self::finish( $state );
		}

		$state['fails'] = 0;
		self::read_items( $state, $data );

		// 全部決まった／WPxAI が止まった／待ち時間の上限 → 決まった分で終える（決まらなかったリンクは通す）。
		if ( ! empty( $data['done'] ) || empty( $data['mac_alive'] ) || $late ) {
			if ( empty( $data['done'] ) && empty( $data['mac_alive'] ) ) {
				self::note_failure( array( 'error' => 'mac_offline' ) );
			}
			delete_transient( self::state_key( $token ) );
			return self::finish( $state );
		}
		return self::wait( $state, self::save_state( $state, $token ), $offset );
	}

	/**
	 * 「まだ結果待ち」の応答。エディタは wait ミリ秒後に、next_offset と job を付けて続きを頼む。
	 */
	private static function wait( $state, $token, $offset ) {
		$waiting = 0;
		foreach ( $state['pending'] as $link ) {
			if ( '' !== $link['check_url'] && ! isset( $state['results'][ $link['check_url'] ] ) ) {
				$waiting++;
			}
		}
		return array(
			'links'       => $state['links'],
			'issues'      => array(),
			'next_offset' => (int) $offset + 1,
			'relay'       => array(
				'job'   => $token,
				'done'  => max( 0, $state['links'] - $waiting ),
				'total' => $state['links'],
				'wait'  => self::POLL_MS,
			),
		);
	}

	/**
	 * 形の検査の結果と、取り次ぎの結果を合わせて、最終結果にする。
	 */
	private static function finish( $state ) {
		$issues = $state['issues'];

		foreach ( $state['pending'] as $link ) {
			$result   = ( '' !== $link['check_url'] && isset( $state['results'][ $link['check_url'] ] ) ) ? $state['results'][ $link['check_url'] ] : null;
			$problems = self::settle_truncated( $link['problems'], $result );
			$found    = $result ? self::problem_from_result( $result ) : null;
			if ( $found ) {
				$problems[] = $found;
			}
			if ( $problems ) {
				$issues[] = array(
					'url'         => $link['url'],
					'anchor_text' => $link['anchor_text'],
					'heading'     => $link['heading'],
					'problems'    => $problems,
				);
			}
		}

		return array(
			'links'       => $state['links'],
			'issues'      => $issues,
			'next_offset' => null,
		);
	}

	/**
	 * 末尾欠けの「疑い」の扱い。開けると分かったら取り消す（これまでと同じ考え方）。
	 * 開けるか分からなかった（決まらなかった・取り次ぎが使えなかった）ときは、エラーではなく警告に下げる。
	 */
	private static function settle_truncated( $problems, $result ) {
		$category = $result ? $result['category'] : '';
		$opens    = in_array( $category, array( 'ok', 'redirect' ), true );
		$broken   = in_array( $category, array( 'not_found', 'server_error', 'unreachable' ), true );
		$out      = array();
		foreach ( $problems as $problem ) {
			if ( 'truncated' === $problem['code'] ) {
				if ( $opens ) {
					continue;
				}
				if ( ! $broken ) {
					$problem['severity'] = LMC_Checker::SEVERITY_WARNING;
					$problem['message'] .= '（リンク先を開いて確かめられなかったため、警告として表示しています）';
				}
			}
			$out[] = $problem;
		}
		return $out;
	}

	/**
	 * 取り次ぎの結果（WPxAI の分類）を、問題1件にする。問題なし・判断しないものは null。
	 *
	 *  not_found / server_error / unreachable → エラー（はっきり開けない）
	 *  suspect（終了の可能性・トップページへの転送） → 警告
	 *  ok / redirect / blocked（アクセス制限。読者のブラウザでは開けることが多い） → 何も出さない
	 */
	private static function problem_from_result( $result ) {
		$status = (int) $result['status'];
		$detail = trim( (string) $result['detail'] );

		switch ( $result['category'] ) {
			case 'not_found':
				return array(
					'code'     => 'http_error',
					'via'      => 'wpxai',
					'severity' => LMC_Checker::SEVERITY_ERROR,
					'message'  => 'リンク先が見つかりません（HTTP ' . ( $status ? $status : 404 ) . '）',
				);

			case 'server_error':
				return array(
					'code'     => 'http_error',
					'via'      => 'wpxai',
					'severity' => LMC_Checker::SEVERITY_ERROR,
					'message'  => 'リンク先がエラーを返しました' . ( $status ? '（HTTP ' . $status . '）' : '' ),
				);

			case 'unreachable':
				// 内部向けのアドレスは WPxAI が開かない（確かめていない）ので、判断しない。
				if ( 'EBLOCKEDADDRESS' === $result['code'] ) {
					return null;
				}
				return array(
					'code'     => 'http_error',
					'via'      => 'wpxai',
					'severity' => LMC_Checker::SEVERITY_ERROR,
					'message'  => 'アクセスできませんでした' . ( '' !== $detail ? ': ' . $detail : '' ),
				);

			case 'suspect':
				return array(
					'code'     => 'link_suspect',
					'severity' => LMC_Checker::SEVERITY_WARNING,
					'message'  => 'リンク先が終了している可能性があります' . ( '' !== $detail ? ': ' . $detail : '' )
						. ( '' !== $result['final_url'] ? '（最終URL: ' . $result['final_url'] . '）' : '' ),
				);
		}
		return null;
	}

	/* ---------- 設定画面: 接続の確認 ---------- */

	/**
	 * 設定画面の「接続を確認」。覚えている札と指示を捨てて、合言葉の確認をやり直す。
	 */
	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'lmc_relay_test' ) ) {
			wp_die( '権限がありません' );
		}
		self::reset();
		$data = self::hello();
		if ( ! empty( $data['ok'] ) ) {
			self::note_ok();
			$notice = 'ok';
		} else {
			self::note_failure( $data );
			$error  = (string) ( $data['error'] ?? '' );
			$notice = ( 'paused' === $error ) ? 'paused' : ( ( 'not_allowed' === $error ) ? 'unlisted' : 'failed' );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=lmc-settings&lmc_relay=' . $notice ) );
		exit;
	}
}
