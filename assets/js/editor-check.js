/**
 * 記事の「更新/公開」ボタンを横取りして、保存前にリンクチェックを実行する。
 * エラーがあれば一覧モーダルを表示して保存を止める。
 * ブロックエディタ・クラシックエディタ両対応。
 */
(function () {
	'use strict';

	if ( typeof lmcConfig === 'undefined' ) {
		return;
	}

	var passedContent = null; // チェック通過時の本文（同じ本文なら再チェックしない）
	var passedAt = 0;         // チェック通過時刻
	var checking = false;     // チェック実行中

	// 他プラグイン（本文ガード等）の確認ポップアップを挟んで再送信されても
	// 再チェックにならないよう、「同じ本文」であれば10分間は通過済みとみなす。
	// 時間ベース（旧: 3秒）だと、確認ポップアップの操作中に失効して
	// チェックが何度も再発火し、ポップアップがループする競合があった。
	var PASS_TTL = 10 * 60 * 1000;

	function recentlyPassed() {
		return null !== passedContent
			&& ( Date.now() - passedAt ) < PASS_TTL
			&& getContent() === passedContent;
	}

	/* ---------- 本文の取得 ---------- */

	function getContent() {
		// ブロックエディタ
		if ( window.wp && wp.data && wp.data.select( 'core/editor' ) ) {
			var content = wp.data.select( 'core/editor' ).getEditedPostContent();
			if ( typeof content === 'string' ) {
				return content;
			}
		}
		// クラシックエディタ（ビジュアル）
		if ( window.tinymce && tinymce.get( 'content' ) && ! tinymce.get( 'content' ).isHidden() ) {
			return tinymce.get( 'content' ).getContent();
		}
		// クラシックエディタ（テキスト）
		var textarea = document.getElementById( 'content' );
		return textarea ? textarea.value : '';
	}

	/* ---------- モーダル・オーバーレイ ---------- */

	function removeOverlay() {
		var el = document.getElementById( 'lmc-overlay' );
		if ( el ) {
			el.remove();
		}
	}

	function showSpinner() {
		removeOverlay();
		var overlay = document.createElement( 'div' );
		overlay.id = 'lmc-overlay';
		overlay.innerHTML =
			'<div class="lmc-modal lmc-modal-spinner">' +
			'<div class="lmc-titlebar"><span class="lmc-titlebar-text">リンクチェック</span></div>' +
			'<div class="lmc-body lmc-body-spinner">' +
			'<span class="lmc-spinner"></span>' +
			'<div>' +
			'<p class="lmc-spinner-title">リンクをチェックしています…</p>' +
			'<p class="lmc-spinner-sub">リンク数が多い場合は少し時間がかかります。</p>' +
			'</div>' +
			'</div>' +
			'</div>';
		document.body.appendChild( overlay );
	}

	function escapeHtml( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str || '';
		return div.innerHTML;
	}

	function showResults( data, retryButton ) {
		removeOverlay();

		var overlay = document.createElement( 'div' );
		overlay.id = 'lmc-overlay';

		// 重大度ごとの件数を集計。
		var errorCount = 0;
		var warnCount  = 0;
		data.issues.forEach( function ( issue ) {
			issue.problems.forEach( function ( p ) {
				if ( p.severity === 'error' ) {
					errorCount++;
				} else {
					warnCount++;
				}
			} );
		} );

		var rows = data.issues.map( function ( issue ) {
			var isError = issue.problems.some( function ( p ) {
				return p.severity === 'error';
			} );

			var problems = issue.problems.map( function ( p ) {
				return '<li class="lmc-problem lmc-problem-' + p.severity + '">' +
					escapeHtml( p.message ) + '</li>';
			} ).join( '' );

			// アクセス系エラー（bot対策の偽エラーの可能性があるもの）には報告ボタンを付ける。
			// WPxAI が本物のブラウザで確かめた結果（via が wpxai）には付けない（ブラウザ検証リストを使わないため）。
			var hasAccessError = issue.problems.some( function ( p ) {
				return 'http_error' === p.code && 'wpxai' !== p.via;
			} );

			return '<div class="lmc-issue ' + ( isError ? 'lmc-sev-error' : 'lmc-sev-warning' ) + '">' +
				'<div class="lmc-issue-top">' +
				'<span class="lmc-badge ' + ( isError ? 'lmc-badge-error' : 'lmc-badge-warning' ) + '">' +
				( isError ? 'エラー' : '警告' ) + '</span>' +
				'<a class="lmc-issue-url" href="' + escapeHtml( issue.url ) + '" target="_blank" rel="noopener noreferrer" title="リンク先を新しいタブで開く">' +
				escapeHtml( issue.url ) + '<span class="lmc-ext">↗</span></a>' +
				'</div>' +
				( issue.anchor_text ? '<div class="lmc-issue-anchor">リンクテキスト: ' + escapeHtml( issue.anchor_text ) + '</div>' : '' ) +
				'<ul class="lmc-problems">' + problems + '</ul>' +
				( hasAccessError ? '<button type="button" class="lmc-false-error" data-url="' + escapeHtml( issue.url ) + '">アクセスできるのにエラーになる</button>' : '' ) +
				'</div>';
		} ).join( '' );

		var note = data.truncated
			? '（リンクが多いため、一部のリンクはアクセス確認を省略しました。省略分は週次の自動巡回でチェックされます）'
			: '';

		var state, title, sub;
		if ( data.issues.length === 0 && ! data.truncated ) {
			state = 'ok';
			title = 'チェック完了';
			sub   = data.links + ' 件のリンクを確認しました。問題はありません。そのまま更新します。';
		} else if ( data.issues.length === 0 && data.truncated ) {
			// 問題は見つからなかったが全リンクは確認できていないので自動更新しない。
			state = 'warning';
			title = 'チェック完了（一部のみ）';
			sub   = data.links + ' 件のリンクを確認し、問題は見つかりませんでした。' + note;
		} else if ( data.has_error ) {
			state = 'error';
			title = 'リンクに問題が見つかりました';
			sub   = '全 ' + data.links + ' リンクを確認しました。修正してから更新してください。' + note;
		} else {
			state = 'warning';
			title = '確認が必要な警告があります';
			sub   = '全 ' + data.links + ' リンクを確認しました。内容を確認のうえ更新してください。' + note;
		}

		var icons = {
			ok: '<svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="14" fill="#34a853"/><path d="M9.5 16.5l4.5 4.5 8.5-9" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>',
			error: '<svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="14" fill="#d93025"/><rect x="14.4" y="8" width="3.2" height="11" rx="1.6" fill="#fff"/><circle cx="16" cy="23" r="2" fill="#fff"/></svg>',
			warning: '<svg viewBox="0 0 32 32"><path d="M16 3L30 28H2z" fill="#f9ab00"/><rect x="14.5" y="12" width="3" height="8" rx="1.5" fill="#fff"/><circle cx="16" cy="24" r="1.8" fill="#fff"/></svg>'
		};

		var summary = [];
		if ( errorCount > 0 ) {
			summary.push( '<span class="lmc-count-error">エラー ' + errorCount + ' 件</span>' );
		}
		if ( warnCount > 0 ) {
			summary.push( '<span class="lmc-count-warning">警告 ' + warnCount + ' 件</span>' );
		}
		summary.push( '確認したリンク ' + data.links + ' 件' );

		var footer = '';
		if ( data.issues.length > 0 ) {
			footer =
				'<div class="lmc-footer">' +
				'<label class="lmc-check"><input type="checkbox" id="lmc-force-check"> このまま更新する</label>' +
				'<span class="lmc-footer-buttons">' +
				'<button type="button" class="lmc-btn lmc-btn-primary" id="lmc-close">閉じて修正する</button>' +
				'<button type="button" class="lmc-btn" id="lmc-force" disabled>更新</button>' +
				'</span>' +
				'</div>';
		}

		overlay.innerHTML =
			'<div class="lmc-modal lmc-state-' + state + '" role="dialog" aria-modal="true" aria-label="' + title + '">' +
			'<div class="lmc-titlebar">' +
			'<span class="lmc-titlebar-text">リンクチェック</span>' +
			'<button type="button" class="lmc-x" id="lmc-x" aria-label="閉じる">&#10005;</button>' +
			'</div>' +
			'<div class="lmc-body">' +
			'<div class="lmc-header">' +
			'<span class="lmc-icon">' + icons[ state ] + '</span>' +
			'<div class="lmc-header-text">' +
			'<h2>' + title + '</h2>' +
			'<p>' + sub + '</p>' +
			'<p class="lmc-summary">' + summary.join( '、' ) + '</p>' +
			'</div>' +
			'</div>' +
			( rows ? '<div class="lmc-issues">' + rows + '</div>' : '' ) +
			'</div>' +
			footer +
			'</div>';

		document.body.appendChild( overlay );

		var close = function () {
			removeOverlay();
		};
		var closeBtn = document.getElementById( 'lmc-close' );
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', close );
		}
		var xBtn = document.getElementById( 'lmc-x' );
		if ( xBtn ) {
			xBtn.addEventListener( 'click', close );
		}

		// 「アクセスできるのにエラーになる」: ドメインをブラウザ検証リストへ登録して再チェック。
		overlay.querySelectorAll( '.lmc-false-error' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				btn.disabled = true;
				btn.textContent = '登録中…';

				var form = new FormData();
				form.append( 'action', 'lmc_false_error' );
				form.append( 'nonce', lmcConfig.falseErrorNonce );
				form.append( 'url', btn.getAttribute( 'data-url' ) );
				form.append( 'post_id', lmcConfig.postId );

				fetch( lmcConfig.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: form } )
					.then( function ( res ) { return res.json(); } )
					.then( function ( data ) {
						if ( ! data.ok ) {
							throw new Error( data.error || '登録に失敗しました' );
						}
						btn.textContent = '✓ 登録しました。再チェックします…';
						setTimeout( function () {
							removeOverlay();
							runCheck( retryButton );
						}, 800 );
					} )
					.catch( function () {
						btn.disabled = false;
						btn.textContent = '登録に失敗しました（もう一度押してください）';
					} );
			} );
		} );

		var forceBtn   = document.getElementById( 'lmc-force' );
		var forceCheck = document.getElementById( 'lmc-force-check' );
		if ( forceBtn && forceCheck ) {
			// チェックを入れたときだけ「更新」ボタンを押せるようにする。
			forceCheck.addEventListener( 'change', function () {
				forceBtn.disabled = ! forceCheck.checked;
			} );
			forceBtn.addEventListener( 'click', function () {
				if ( ! forceCheck.checked ) {
					return;
				}
				removeOverlay();
				proceedSave( retryButton );
			} );
		}

		// 問題なし → 自動で保存続行。
		if ( data.issues.length === 0 ) {
			setTimeout( function () {
				removeOverlay();
				proceedSave( retryButton );
			}, 900 );
		}
	}

	function showCheckError( message, retryButton ) {
		removeOverlay();
		var overlay = document.createElement( 'div' );
		overlay.id = 'lmc-overlay';
		overlay.innerHTML =
			'<div class="lmc-modal lmc-state-error" role="dialog" aria-modal="true">' +
			'<div class="lmc-titlebar"><span class="lmc-titlebar-text">リンクチェック</span></div>' +
			'<div class="lmc-body">' +
			'<div class="lmc-header">' +
			'<span class="lmc-icon"><svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="14" fill="#d93025"/><rect x="14.4" y="8" width="3.2" height="11" rx="1.6" fill="#fff"/><circle cx="16" cy="23" r="2" fill="#fff"/></svg></span>' +
			'<div class="lmc-header-text">' +
			'<h2>チェックを実行できませんでした</h2>' +
			'<p>' + escapeHtml( message ) + '</p>' +
			'</div>' +
			'</div>' +
			'</div>' +
			'<div class="lmc-footer">' +
			'<label class="lmc-check"><input type="checkbox" id="lmc-force-check"> チェックせずに更新する</label>' +
			'<span class="lmc-footer-buttons">' +
			'<button type="button" class="lmc-btn lmc-btn-primary" id="lmc-close">閉じる</button>' +
			'<button type="button" class="lmc-btn" id="lmc-force" disabled>更新</button>' +
			'</span>' +
			'</div></div>';
		document.body.appendChild( overlay );

		document.getElementById( 'lmc-close' ).addEventListener( 'click', removeOverlay );
		var errForce = document.getElementById( 'lmc-force' );
		var errCheck = document.getElementById( 'lmc-force-check' );
		errCheck.addEventListener( 'change', function () {
			errForce.disabled = ! errCheck.checked;
		} );
		errForce.addEventListener( 'click', function () {
			if ( ! errCheck.checked ) {
				return;
			}
			removeOverlay();
			proceedSave( retryButton );
		} );
	}

	/* ---------- 保存の続行 ---------- */

	function proceedSave( button ) {
		passedContent = getContent();
		passedAt = Date.now();

		// WP本体が送信開始時に無効化したボタン類を戻す（戻さないと
		// 直前にブロックされた送信の名残でクリックが握り潰される）。
		if ( window.jQuery ) {
			jQuery( document ).trigger( 'autosave-enable-buttons' );
		}

		if ( button && document.body.contains( button ) && ! button.disabled ) {
			button.click();
		} else if ( button && button.form && button.form.requestSubmit ) {
			// ボタンが他プラグインに無効化されている場合は submit イベント経由で
			// 送信を試み、ブロックしている側に案内（エラー表示）を出させる。
			button.form.requestSubmit( button );
		} else if ( window.wp && wp.data && wp.data.dispatch( 'core/editor' ) ) {
			wp.data.dispatch( 'core/editor' ).savePost();
		}
	}

	/* ---------- チェック実行 ---------- */

	// admin-ajax.php 経由のチェック（REST APIがWAF等でブロックされるサイト用）
	function runCheckViaAjax( content, offset, relayJob ) {
		var form = new FormData();
		form.append( 'action', 'lmc_check' );
		form.append( 'nonce', lmcConfig.ajaxNonce );
		form.append( 'post_id', lmcConfig.postId );
		form.append( 'content', content );
		form.append( 'link_offset', offset || 0 );
		if ( lmcConfig.relay ) {
			form.append( 'relay', '1' );
			form.append( 'relay_job', relayJob || '' );
		}

		return fetch( lmcConfig.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: form
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'サーバーエラー（HTTP ' + res.status + '）' );
			}
			return res.json();
		} );
	}

	// REST API 経由のチェック。
	function runCheckViaRest( content, offset, relayJob ) {
		return fetch( lmcConfig.restUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': lmcConfig.nonce
			},
			credentials: 'same-origin',
			body: JSON.stringify( {
				post_id: lmcConfig.postId,
				content: content,
				link_offset: offset || 0,
				// 「WPxAI で確かめる」: アクセス確認を取り次ぎに任せる（relay_job は結果待ちの番号）。
				relay: !! lmcConfig.relay,
				relay_job: relayJob || ''
			} )
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'サーバーエラー（HTTP ' + res.status + '）' );
			}
			return res.json();
		} );
	}

	// スピナーに進捗を表示（分割チェックの続きを待っている間）。
	function updateSpinnerProgress( checkedCount, total ) {
		var sub = document.querySelector( '#lmc-overlay .lmc-spinner-sub' );
		if ( sub && total ) {
			sub.textContent = total + ' 件のリンクのうち ' + checkedCount + ' 件まで確認しました。続きをチェックしています…';
		}
	}

	// サーバーは時間内に終わらない場合 next_offset（続きの開始位置）を返す。
	// その場合は続きを自動でリクエストし、全リンクのチェックが終わるまで繰り返す。
	//
	// 「WPxAI で確かめる」のときは、同じ仕組みで取り次ぎの結果を待つ。サーバーは結果待ちの間
	// relay（job=結果待ちの番号、wait=次に聞くまでのミリ秒）を返すので、少し待ってから続きを頼む
	// （サーバーの1回のリクエストを長く握らないため）。待ち時間の上限はサーバーが決める。
	function runCheck( retryButton ) {
		if ( checking ) {
			return;
		}
		checking = true;
		showSpinner();

		var content  = getContent();
		var merged   = { links: 0, issues: [], has_error: false, truncated: false };
		var useAjax  = false;
		var rounds   = 0;
		var MAX_ROUNDS = 50; // 念のための上限（1回に最低1リンクは必ず進む）。

		function finish( data ) {
			merged.checked_at = data.checked_at;
			checking = false;
			showResults( merged, retryButton );
		}

		function step( offset, relayJob ) {
			rounds++;
			var request = useAjax ? runCheckViaAjax( content, offset, relayJob ) : runCheckViaRest( content, offset, relayJob );

			request
				.then( function ( data ) {
					if ( data && data.error ) {
						throw new Error( data.error );
					}
					merged.links     = data.links || merged.links;
					merged.issues    = merged.issues.concat( data.issues || [] );
					merged.has_error = merged.has_error || !! data.has_error;

					var hasNext = ( typeof data.next_offset === 'number' ) && data.next_offset > offset;
					if ( hasNext && data.relay && rounds < MAX_ROUNDS ) {
						// 取り次ぎの結果待ち。数秒おいてから結果を取りに行く。
						updateSpinnerProgress( data.relay.done, data.relay.total );
						setTimeout( function () {
							step( data.next_offset, data.relay.job );
						}, Math.max( 500, parseInt( data.relay.wait, 10 ) || 2000 ) );
						return;
					}
					if ( hasNext && rounds < MAX_ROUNDS ) {
						updateSpinnerProgress( data.next_offset, data.links );
						step( data.next_offset );
						return;
					}
					// 旧サーバー（next_offset未対応）が打ち切った場合、または上限到達時のみ
					// 「一部のみ」の表示になる。通常は必ず全リンク確認して終わる。
					merged.truncated = hasNext || ( !! data.truncated && typeof data.next_offset !== 'number' );
					finish( data );
				} )
				.catch( function ( err ) {
					// REST接続が切れた（Failed to fetch 等）場合や403の場合は、
					// 同じ位置から admin-ajax 経由に切り替えてもう一度だけ試す。
					if ( ! useAjax ) {
						useAjax = true;
						step( offset, relayJob );
						return;
					}
					checking = false;
					showCheckError( err.message, retryButton );
				} );
		}

		step( 0 );
	}

	/* ---------- クリックの横取り ---------- */

	function isSaveButton( el ) {
		if ( ! el ) {
			return null;
		}
		// ブロックエディタの「更新/公開」ボタン
		var btn = el.closest( '.editor-post-publish-button, .editor-post-publish-button__button' );
		if ( btn ) {
			return btn;
		}
		// クラシックエディタの「更新/公開」ボタン
		btn = el.closest( '#publish' );
		return btn;
	}

	document.addEventListener( 'click', function ( event ) {
		if ( ! lmcConfig.blockOnError ) {
			return;
		}
		if ( checking || recentlyPassed() ) {
			return;
		}

		var button = isSaveButton( event.target );
		if ( ! button ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();
		runCheck( button );
	}, true ); // capture段階で横取り

	// クラシックエディタ: この送信が「公開/更新」にならない保存（下書き保存など）か。
	//
	// 以前は、どのボタンからの送信でもチェックし、通過後に #publish（公開）を押し直していたため、
	// 「下書きとして保存」やタイトル欄のEnterで、下書きの記事が公開されてしまっていた。
	//  - 「下書きとして保存」「レビュー待ちとして保存」（#save-post）は、常に下書き側の保存。
	//  - タイトル欄のEnter等（本体の隠しボタン #save が送信元になる）は、記事の今の状態のまま
	//    保存される。公開済み（公開・予約・非公開）の記事では「更新」と同じなのでチェックする。
	function isDraftSave( form, submitter ) {
		if ( submitter && 'publish' === submitter.id ) {
			return false;
		}
		if ( submitter && 'save-post' === submitter.id ) {
			return true;
		}
		var original = form.querySelector( '#original_post_status' );
		var status   = original ? original.value : '';
		return -1 === [ 'publish', 'future', 'private' ].indexOf( status );
	}

	// クラシックエディタ: タイトル欄でのEnterキー等、ボタンを経由しない
	// フォーム送信もチェックを通す。
	document.addEventListener( 'submit', function ( event ) {
		if ( ! lmcConfig.blockOnError ) {
			return;
		}
		if ( checking || recentlyPassed() ) {
			return;
		}

		var form = event.target;
		if ( ! form || 'post' !== form.id ) {
			return;
		}

		// プレビュー（本体が wp-preview に値を入れてから送信する）は保存ではないので通す。
		var preview = form.querySelector( '#wp-preview' );
		if ( preview && preview.value ) {
			return;
		}

		// 送信元のボタン（古いブラウザでは submitter がないので、フォーカス中のボタンで代用）。
		var submitter = event.submitter || null;
		if ( ! submitter && document.activeElement && document.activeElement.form === form
			&& /^(submit|image)$/i.test( document.activeElement.type || '' ) ) {
			submitter = document.activeElement;
		}

		// 下書き保存はチェックせずに通す（公開/更新のときだけチェックする）。
		if ( isDraftSave( form, submitter ) ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();
		// チェック通過後は、送信元と同じボタンで送信し直す（公開ボタンに差し替えない）。
		runCheck( submitter || document.getElementById( 'publish' ) );
	}, true );

} )();
