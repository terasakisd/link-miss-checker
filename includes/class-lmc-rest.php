<?php
/**
 * エディタの「更新前チェック」用 REST API。
 *
 * POST /wp-json/lmc/v1/check
 *   body: { post_id: number, content: string, link_offset?: number, relay?: bool, relay_job?: string }
 *   return: { links: number, issues: [...], has_error: bool, next_offset: number|null, checked_at: string }
 *
 * relay は「WPxAI で確かめる」に対応したエディタJSが付ける印。付いていて、設定が
 * 「WPxAI で確かめる」のときだけ、アクセス確認を取り次ぎに任せる（LMC_Relay）。
 * 古いエディタJS（更新前から開いたままの編集画面）には、これまでどおりこのサーバーで確かめて返す。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LMC_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// REST APIがWAF等でブロックされるサイト向けのフォールバック経路。
		add_action( 'wp_ajax_lmc_check', array( __CLASS__, 'handle_ajax_check' ) );
		// 「アクセスできるのにエラーになる」ボタン: ドメインをブラウザ検証リストへ登録。
		add_action( 'wp_ajax_lmc_false_error', array( __CLASS__, 'handle_false_error' ) );
	}

	/**
	 * admin-ajax.php 経由のチェック（RESTが403等で使えないサイト用）。
	 */
	public static function handle_ajax_check() {
		check_ajax_referer( 'lmc_check', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json( array( 'error' => '権限がありません' ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$content = isset( $_POST['content'] ) ? (string) wp_unslash( $_POST['content'] ) : '';
		$offset  = isset( $_POST['link_offset'] ) ? max( 0, (int) $_POST['link_offset'] ) : 0;
		$relay   = ! empty( $_POST['relay'] );
		$job     = isset( $_POST['relay_job'] ) ? sanitize_key( wp_unslash( $_POST['relay_job'] ) ) : '';

		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json( array( 'error' => '権限がありません' ), 403 );
		}

		wp_send_json( self::run_check( $post_id, $content, $offset, $relay, $job ) );
	}

	public static function register_routes() {
		// ブラウザ検証対象URLの一覧（Mac側の週次死活確認が取得する。
		// URLは公開記事に載っているものなので公開可）。
		register_rest_route( 'lmc/v1', '/browser-targets', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'handle_browser_targets' ),
		) );

		// 週次巡回の最新結果（管理画面「リンク巡回結果」と同じ内容）。
		// Mac側の週次通知が全サイト分を取得し、まとめてChatworkへ通知する。
		// 公開記事に載っているリンクの情報なので公開可（エラーの生メッセージは返さない）。
		register_rest_route( 'lmc/v1', '/scan-results', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'handle_scan_results' ),
		) );

		register_rest_route( 'lmc/v1', '/check', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle_check' ),
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'args'                => array(
				'post_id' => array(
					'type'     => 'integer',
					'required' => false,
					'default'  => 0,
				),
				'content' => array(
					'type'     => 'string',
					'required' => false,
					'default'  => '',
				),
				'link_offset' => array(
					'type'     => 'integer',
					'required' => false,
					'default'  => 0,
				),
				'relay' => array(
					'type'     => 'boolean',
					'required' => false,
					'default'  => false,
				),
				'relay_job' => array(
					'type'     => 'string',
					'required' => false,
					'default'  => '',
				),
			),
		) );
	}

	/**
	 * 「アクセスできるのにエラーになる」の報告を受けて、
	 * ドメインをブラウザ検証リストに登録し、URLを週次死活確認の対象として記録する。
	 */
	public static function handle_false_error() {
		check_ajax_referer( 'lmc_false_error', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json( array( 'error' => '権限がありません' ), 403 );
		}

		$url     = esc_url_raw( wp_unslash( $_POST['url'] ?? '' ) );
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			wp_send_json( array( 'error' => 'URLが不正です' ), 400 );
		}

		$patterns = LMC_Settings::browser_check_patterns();
		if ( ! in_array( $host, $patterns, true ) ) {
			// 保存済みの値に既定値を補ったものを土台にする。保存済みの配列だけを書き戻すと、
			// 欠けているキー（設定を一度も保存していないサイトでは全部）が「オフ」として保存され、
			// 「エラー時に更新を止める」まで切れてしまう。
			$settings = LMC_Settings::get();
			$current  = trim( (string) ( $settings['browser_check_patterns'] ?? '' ) );
			$settings['browser_check_patterns'] = trim( $current . "\n" . $host );
			update_option( LMC_Settings::OPTION_KEY, $settings );
		}

		LMC_Checker::record_browser_target( $url, $post_id );

		wp_send_json( array( 'ok' => true, 'host' => $host ) );
	}

	/**
	 * ブラウザ検証対象URLの一覧を返す。
	 */
	public static function handle_browser_targets() {
		$targets = get_option( 'lmc_browser_targets', array() );
		$list    = array();
		if ( is_array( $targets ) ) {
			foreach ( $targets as $url => $info ) {
				$list[] = array(
					'url'        => $url,
					'post_title' => (string) ( $info['post_title'] ?? '' ),
				);
			}
		}
		return rest_ensure_response( array(
			'site'    => get_bloginfo( 'name' ),
			'targets' => $list,
		) );
	}

	/**
	 * 週次巡回の最新結果を返す。
	 * site_notifies=true のサイトは自分でChatworkへ通知済みなので、Mac側は重複通知しない。
	 */
	public static function handle_scan_results() {
		$results     = get_option( LMC_Cron::OPTION_RESULTS, null );
		$finished_at = '';
		$finished_ts = 0;
		$total_posts = 0;
		$issues      = array();

		if ( is_array( $results ) && ! empty( $results['finished_at'] ) ) {
			$finished_at = (string) $results['finished_at'];
			$finished_ts = (int) strtotime( get_gmt_from_date( $finished_at ) . ' UTC' );
			$total_posts = (int) ( $results['total_posts'] ?? 0 );

			foreach ( (array) ( $results['issues'] ?? array() ) as $issue ) {
				$summary  = LMC_Notifier::issue_labels( $issue );
				$issues[] = array(
					'post_title' => (string) ( $issue['post_title'] ?? '' ),
					'url'        => (string) ( $issue['url'] ?? '' ),
					'labels'     => $summary['labels'],
					'is_error'   => $summary['is_error'],
				);
			}
		}

		return rest_ensure_response( array(
			'site'          => get_bloginfo( 'name' ),
			'finished_at'   => $finished_at,
			'finished_ts'   => $finished_ts,
			'total_posts'   => $total_posts,
			'site_notifies' => ( 'chatwork' === LMC_Settings::get( 'notify_service' ) ),
			'issues'        => $issues,
		) );
	}

	public static function handle_check( WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$content = (string) $request->get_param( 'content' );
		$offset  = max( 0, (int) $request->get_param( 'link_offset' ) );

		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'lmc_forbidden', '権限がありません', array( 'status' => 403 ) );
		}

		$relay = (bool) $request->get_param( 'relay' );
		$job   = sanitize_key( (string) $request->get_param( 'relay_job' ) );

		return rest_ensure_response( self::run_check( $post_id, $content, $offset, $relay, $job ) );
	}

	/**
	 * チェック本体（RESTとadmin-ajaxで共通）。
	 *
	 * @param int    $post_id 投稿ID。
	 * @param string $content 本文HTML（空なら保存済み本文を使用）。
	 * @param int    $offset  チェックを開始するリンク位置（分割チェックの再開用）。
	 * @param bool   $relay   エディタJSが「WPxAI で確かめる」に対応しているか。
	 * @param string $job     取り次ぎの結果待ちの番号（結果待ちの続きのリクエストのとき）。
	 * @return array links / issues / has_error / next_offset / checked_at（結果待ちの間は relay も）
	 */
	public static function run_check( $post_id, $content, $offset = 0, $relay = false, $job = '' ) {
		// 本文が送られてこなければ保存済みの本文を使う。
		if ( '' === $content && $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$content = $post->post_content;
			}
		}

		// チェック中のタイムアウト対策で実行時間を拡張。
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}

		// link_offset を渡すと分割チェックモードになり、時間内に終わらない場合は
		// next_offset（続きの開始位置）が返る。エディタ側がそれを受けて続きを
		// 自動リクエストするため、リンクが何本あっても全リンク必ずチェックされる。
		//
		// 「WPxAI で確かめる」のときは、アクセス確認を取り次ぎに任せる。最初のリクエスト（offset=0）で
		// 預け、以降は結果待ちの番号（relay_job）つきのリクエストで結果を取りに行く。
		// 取り次ぎが「各サイトのサーバーで確かめる」と指示しているときは null が返り、従来の検査になる。
		$result = null;
		if ( $relay && LMC_Relay::enabled() && ( '' !== $job || 0 === $offset ) ) {
			$result = LMC_Relay::check( $post_id, $content, $offset, $job );
			if ( isset( $result['error'] ) ) {
				return array( 'error' => $result['error'] );
			}
		}
		if ( null === $result ) {
			$result = LMC_Checker::check_content( $content, array(
				'post_id'     => $post_id,
				'link_offset' => $offset,
			) );
		}

		$has_error = false;
		foreach ( $result['issues'] as $issue ) {
			foreach ( $issue['problems'] as $problem ) {
				if ( LMC_Checker::SEVERITY_ERROR === $problem['severity'] ) {
					$has_error = true;
					break 2;
				}
			}
		}

		$next_offset = isset( $result['next_offset'] ) ? $result['next_offset'] : null;

		$response = array(
			'links'       => $result['links'],
			'issues'      => $result['issues'],
			'has_error'   => $has_error,
			// 旧バージョンのエディタJS向け互換: 続きがある間はtruncated扱いにして
			// 「全部確認できた」と誤表示されないようにする。
			'truncated'   => ( null !== $next_offset ),
			'next_offset' => $next_offset,
			'checked_at'  => current_time( 'mysql' ),
		);
		if ( isset( $result['relay'] ) ) {
			// 取り次ぎの結果待ち。エディタは relay.wait ミリ秒後に、relay.job を付けて続きを頼む。
			$response['relay'] = $result['relay'];
		}

		// 最終チェック結果を投稿メタに記録（監査用。チェック完了時のみ）。
		if ( $post_id && null === $next_offset ) {
			update_post_meta( $post_id, '_lmc_last_check', array(
				'checked_at'   => $response['checked_at'],
				'content_hash' => md5( $content ),
				'links'        => $result['links'],
				'issue_count'  => count( $result['issues'] ),
				'has_error'    => $has_error,
			) );
		}

		return $response;
	}
}
