<?php
/**
 * 典礼暦 (liturgical calendar) — standalone library. No WordPress required.
 *
 * Reads a public ICS feed (default: カトリック中央協議会「こよみ」), caches it as a JSON file
 * and renders a month calendar, a day detail dialog and a keyword search.
 * Settings live at the top of index.php and are passed in via lc_setup().
 *
 * Requires PHP 7.4+ with mbstring. Fetching uses cURL when available, otherwise allow_url_fopen.
 */

/* ======================================================================
 * Settings
 * ====================================================================== */

/**
 * Store / read settings. Call once with an array (index.php), then without arguments.
 */
function lc_config( ?array $set = null ) {
	static $config = array(
		'ics_url'   => '',
		'title'     => '典礼暦',
		'diocese'   => '',
		'source'    => '',
		'cache_ttl' => 43200,
		'cache_dir' => '',
		'timezone'  => 'Asia/Tokyo',
	);
	if ( null !== $set ) {
		$config = array_merge( $config, $set );
	}
	return $config;
}

function lc_setup( array $settings ) {
	lc_config( $settings );
}

/* ======================================================================
 * Helpers
 * ====================================================================== */

/** Escape for HTML text and attributes. */
function lc_h( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function lc_tz() {
	return new DateTimeZone( lc_config()['timezone'] );
}

function lc_today() {
	return new DateTimeImmutable( 'today', lc_tz() );
}

/** Path of the current page (without query string) — all links point back to it. */
function lc_base_url() {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$path = strtok( $uri, '?' );
	return ( false === $path || '' === $path ) ? './' : $path;
}

/** Link to this page with query parameters. */
function lc_url( array $params = array() ) {
	$params = array_filter( $params, 'strlen' );
	return lc_base_url() . ( $params ? '?' . http_build_query( $params ) : '' );
}

/** Read a GET parameter as a trimmed plain string (max length). */
function lc_get( $key, $max = 50 ) {
	if ( ! isset( $_GET[ $key ] ) || is_array( $_GET[ $key ] ) ) {
		return '';
	}
	$value = trim( strip_tags( (string) $_GET[ $key ] ) );
	return mb_substr( preg_replace( '/[\x00-\x1F\x7F]/u', '', $value ), 0, $max );
}

/** Parse Y-m-d strictly (rejects 2026-02-31); null when invalid. */
function lc_parse_date( $value, $format = 'Y-m-d' ) {
	if ( '' === $value ) {
		return null;
	}
	$d = DateTimeImmutable::createFromFormat( '!' . $format, $value, lc_tz() );
	return ( $d && $d->format( $format ) === $value ) ? $d : null;
}

function lc_weekday( DateTimeImmutable $d ) {
	return array( '日', '月', '火', '水', '木', '金', '土' )[ (int) $d->format( 'w' ) ];
}

/* ======================================================================
 * Data: fetch, cache, parse
 * ====================================================================== */

/** Cache file location; falls back to the system temp dir when the configured dir isn't writable. */
function lc_cache_file() {
	$dir = lc_config()['cache_dir'];
	if ( $dir && ! is_dir( $dir ) ) {
		@mkdir( $dir, 0755, true );
	}
	if ( ! $dir || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
		$dir = sys_get_temp_dir();
	}
	return rtrim( $dir, '/\\' ) . '/liturgy-' . md5( lc_config()['ics_url'] ) . '.json';
}

/** Download a URL; '' on failure. */
function lc_fetch( $url ) {
	if ( function_exists( 'curl_init' ) ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_TIMEOUT        => 15,
				CURLOPT_USERAGENT      => 'liturgy-calendar',
			)
		);
		$body = curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch ); // no-op (and deprecated) since PHP 8
		}
		return ( 200 === $code && is_string( $body ) ) ? $body : '';
	}
	$context = stream_context_create( array( 'http' => array( 'timeout' => 15, 'user_agent' => 'liturgy-calendar' ) ) );
	$body    = @file_get_contents( $url, false, $context );
	return is_string( $body ) ? $body : '';
}

/**
 * Full table: [ 'Ymd' => [ raw SUMMARY, ... ], ... ] sorted by date.
 * Fresh cache → use it. Otherwise fetch; if that fails, keep serving the stale cache
 * (and retry in an hour).
 */
function lc_table() {
	static $table = null;
	if ( null !== $table ) {
		return $table;
	}

	$file  = lc_cache_file();
	$stale = null;
	if ( is_readable( $file ) ) {
		$cached = json_decode( (string) file_get_contents( $file ), true );
		if ( is_array( $cached ) && isset( $cached['expires'], $cached['table'] ) && is_array( $cached['table'] ) ) {
			if ( $cached['expires'] > time() ) {
				return $table = $cached['table'];
			}
			$stale = $cached['table'];
		}
	}

	$parsed = lc_parse_ics( lc_fetch( lc_config()['ics_url'] ) );
	if ( $parsed ) {
		$table = $parsed;
		$ttl   = (int) lc_config()['cache_ttl'];
	} else {
		$table = $stale ? $stale : array();
		$ttl   = 3600;
	}
	@file_put_contents(
		$file,
		json_encode( array( 'expires' => time() + $ttl, 'table' => $table ), JSON_UNESCAPED_UNICODE ),
		LOCK_EX
	);
	return $table;
}

/** Parse ICS text into [ 'Ymd' => [ summary, ... ] ]. */
function lc_parse_ics( $ics ) {
	$ics = preg_replace( "/\r?\n[ \t]/", '', (string) $ics ); // unfold continuation lines
	preg_match_all( '/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $matches );

	$table = array();
	foreach ( $matches[1] as $event ) {
		if ( ! preg_match( '/^DTSTART(?:;[^:\r\n]*)?:(\d{8})/m', $event, $d ) ) {
			continue;
		}
		if ( ! preg_match( '/^SUMMARY(?:;[^:\r\n]*)?:(.*?)\r?$/m', $event, $s ) ) {
			continue;
		}
		$title = str_replace( array( '\\n', '\\N', '\\,', '\\;', '\\\\' ), array( ' ', ' ', ',', ';', '\\' ), $s[1] );
		$title = trim( preg_replace( '/^[\s　]+|[\s　]+$/u', '', $title ) );
		if ( '' !== $title ) {
			$table[ $d[1] ][] = $title;
		}
	}
	foreach ( $table as $ymd => $titles ) {
		$table[ $ymd ] = array_values( array_unique( $titles ) );
	}
	ksort( $table, SORT_STRING );
	return $table;
}

/** First and last date (Ymd strings) with data, or null. */
function lc_range() {
	$keys = array_keys( lc_table() );
	if ( ! $keys ) {
		return null;
	}
	return array( (string) reset( $keys ), (string) end( $keys ) );
}

/* ======================================================================
 * Classification
 * ====================================================================== */

/** Rank order and badge labels. Lower weight = shown first. */
function lc_ranks() {
	return array(
		'solemnity'  => array( 'weight' => 0, 'label' => '祭日' ),
		'holy'       => array( 'weight' => 1, 'label' => '' ),             // 灰の水曜日・聖木曜日 etc.
		'sunday'     => array( 'weight' => 2, 'label' => '主日' ),
		'feast'      => array( 'weight' => 3, 'label' => '祝日' ),
		'memorial'   => array( 'weight' => 4, 'label' => '記念日' ),       // feed: 【記念】 (義務の記念日)
		'optional'   => array( 'weight' => 5, 'label' => '任意の記念日' ), // feed: 【任意】
		'observance' => array( 'weight' => 6, 'label' => '' ),             // 祈願日・献金・国民の祝日 etc.
	);
}

/** Other dioceses' entries (「◯◯教区…」) are hidden unless they mention the configured diocese. */
function lc_is_hidden( $title ) {
	$diocese = lc_config()['diocese'];
	if ( '' === $diocese ) {
		return false;
	}
	return false !== mb_strpos( $title, '教区' ) && false === mb_strpos( $title, $diocese );
}

/**
 * Classified, sorted entries for one day.
 *
 * @return array{entries: array<int, array{title: string, rank: string, label: string}>, week: string}
 */
function lc_get_day( $ymd ) {
	$table = lc_table();
	$ranks = lc_ranks();
	$day   = array( 'entries' => array(), 'week' => '' );
	$ymd   = (string) $ymd;
	if ( empty( $table[ $ymd ] ) ) {
		return $day;
	}

	foreach ( $table[ $ymd ] as $i => $title ) {
		if ( lc_is_hidden( $title ) ) {
			continue;
		}
		// Week note: standalone 「（年間第34週）」 or appended 「諸聖人【祭日】（年間第31週）」.
		if ( preg_match( '/[（(]((?:年間|待降節|降誕節|四旬節|復活節)第[0-9０-９]+週)[）)]/u', $title, $w ) ) {
			$day['week'] = $w[1];
			$title       = trim( str_replace( $w[0], '', $title ) );
			if ( '' === $title ) {
				continue;
			}
		}

		$rank = 'observance';
		if ( preg_match( '/【(祭日|祝日|記念|任意)】/u', $title, $l ) ) {
			$rank  = array( '祭日' => 'solemnity', '祝日' => 'feast', '記念' => 'memorial', '任意' => 'optional' )[ $l[1] ];
			$title = trim( str_replace( $l[0], '', $title ) );
		} elseif ( preg_match( '/^(灰の水曜日|聖木曜日|聖金曜日|聖土曜日)/u', $title ) ) {
			$rank = 'holy';
		} elseif ( false !== mb_strpos( $title, '主日' ) ) {
			$rank = 'sunday';
		}

		$day['entries'][] = array( 'title' => $title, 'rank' => $rank, 'label' => $ranks[ $rank ]['label'], '_i' => $i );
	}

	usort(
		$day['entries'],
		function ( $a, $b ) use ( $ranks ) {
			return array( $ranks[ $a['rank'] ]['weight'], $a['_i'] ) <=> array( $ranks[ $b['rank'] ]['weight'], $b['_i'] );
		}
	);
	foreach ( $day['entries'] as &$entry ) {
		unset( $entry['_i'] );
	}
	unset( $entry );
	return $day;
}

/**
 * Name for a day the feed leaves empty (an ordinary weekday), derived from the preceding days:
 *   「年間第31主日」 / 「（年間第31週）」 → 年間第31週の木曜日
 *   「灰の水曜日」 → 灰の水曜日後の金曜日   「主の公現」 → 主の公現後の月曜日
 * '' when it can't be derived.
 */
function lc_weekday_label( $ymd ) {
	$table = lc_table();
	$date  = DateTimeImmutable::createFromFormat( '!Ymd', (string) $ymd, lc_tz() );
	if ( ! $date ) {
		return '';
	}
	$dow = lc_weekday( $date ) . '曜日';

	for ( $back = 0; $back <= 6; $back++ ) {
		$day = $date->modify( "-{$back} days" );
		$key = $day->format( 'Ymd' );
		foreach ( isset( $table[ $key ] ) ? $table[ $key ] : array() as $title ) {
			if ( lc_is_hidden( $title ) ) {
				continue;
			}
			if ( preg_match( '/((?:年間|待降節|降誕節|四旬節|復活節)第[0-9０-９]+)(?:週|主日)/u', $title, $m ) ) {
				return $m[1] . '週の' . $dow;
			}
			if ( $back > 0 && 0 === mb_strpos( $title, '灰の水曜日' ) ) {
				return '灰の水曜日後の' . $dow;
			}
			if ( $back > 0 && 0 === mb_strpos( $title, '主の公現' ) ) {
				return '主の公現後の' . $dow;
			}
		}
		if ( '0' === $day->format( 'w' ) ) {
			break;
		}
	}
	return '';
}

/* ======================================================================
 * Search
 * ====================================================================== */

/** Full-width ASCII → half-width, half-width kana → full-width, lower case. */
function lc_normalize( $text ) {
	return mb_strtolower( mb_convert_kana( trim( (string) $text ), 'asKV', 'UTF-8' ), 'UTF-8' );
}

/**
 * Keyword search (space-separated words are ANDed).
 *
 * @return array{results: array<int, array{ymd: string, title: string, rank: string, label: string}>, total: int}
 */
function lc_search( $query, $include_past = false, $limit = 200 ) {
	$terms = array_filter( preg_split( '/\s+/u', lc_normalize( $query ) ), 'strlen' );
	$out   = array( 'results' => array(), 'total' => 0 );
	if ( ! $terms ) {
		return $out;
	}
	$from = $include_past ? 0 : (int) lc_today()->format( 'Ymd' );

	foreach ( array_keys( lc_table() ) as $ymd ) {
		if ( (int) $ymd < $from ) {
			continue;
		}
		foreach ( lc_get_day( $ymd )['entries'] as $entry ) {
			$haystack = lc_normalize( $entry['title'] );
			foreach ( $terms as $term ) {
				if ( false === mb_strpos( $haystack, $term ) ) {
					continue 2;
				}
			}
			$out['total']++;
			if ( count( $out['results'] ) < $limit ) {
				$out['results'][] = array( 'ymd' => (string) $ymd ) + $entry;
			}
		}
	}
	return $out;
}

/* ======================================================================
 * Rendering
 * ====================================================================== */

/** Search results (page load and ?ajax=search). */
function lc_render_search_results( $query, $include_past = false ) {
	$limit  = 200;
	$search = lc_search( $query, $include_past, $limit );
	$scope  = $include_past ? 'すべての期間' : '今日以降';

	// Highlight: escape first, then wrap each (escaped) word.
	$words     = array_filter( preg_split( '/\s+/u', trim( $query ) ), 'strlen' );
	$highlight = function ( $title ) use ( $words ) {
		$html = lc_h( $title );
		foreach ( $words as $word ) {
			$html = preg_replace( '/' . preg_quote( lc_h( $word ), '/' ) . '/iu', '<mark>$0</mark>', $html );
		}
		return $html;
	};

	if ( ! $search['total'] ) {
		echo '<p class="lit-search-summary">「' . lc_h( $query ) . '」に一致する暦は見つかりませんでした（' . lc_h( $scope ) . '）。</p>';
		return;
	}

	echo '<p class="lit-search-summary">「' . lc_h( $query ) . '」の検索結果：<strong>' . (int) $search['total'] . '件</strong>（' . lc_h( $scope ) . '）</p>';
	echo '<ol class="lit-search-list">';
	foreach ( $search['results'] as $row ) {
		$date = DateTimeImmutable::createFromFormat( '!Ymd', $row['ymd'], lc_tz() );
		$iso  = $date->format( 'Y-m-d' );
		printf(
			'<li class="rank-%1$s"><a href="%2$s" data-lit-date="%3$s" rel="nofollow"><time datetime="%3$s">%4$s</time>%5$s<span class="lit-search-title">%6$s</span></a></li>',
			lc_h( $row['rank'] ),
			lc_h( lc_url( array( 'lit_month' => $date->format( 'Y-m' ), 'lit_date' => $iso ) ) ),
			lc_h( $iso ),
			lc_h( $date->format( 'Y年n月j日' ) . '（' . lc_weekday( $date ) . '）' ),
			$row['label'] ? '<span class="lit-badge">' . lc_h( $row['label'] ) . '</span>' : '',
			$highlight( $row['title'] )
		);
	}
	echo '</ol>';
	if ( $search['total'] > $limit ) {
		echo '<p class="lit-search-more">最初の' . (int) $limit . '件を表示しています。キーワードを追加して絞り込んでください。</p>';
	}
}

/** Search block (form + results). */
function lc_render_search_block() {
	$query = lc_get( 'lit_q' );
	$all   = '' !== lc_get( 'lit_all' );
	?>
	<div class="liturgy-search" data-endpoint="<?php echo lc_h( lc_url( array( 'ajax' => 'search' ) ) ); ?>">
		<form class="lit-search-form" role="search" method="get" action="<?php echo lc_h( lc_base_url() ); ?>">
			<label for="lit-q" class="lit-search-label">暦をキーワードで検索</label>
			<div class="lit-search-row">
				<input type="search" id="lit-q" name="lit_q" maxlength="50" autocomplete="off"
					placeholder="例：マリア、ヨセフ、主日、献金" value="<?php echo lc_h( $query ); ?>">
				<button type="submit" class="lit-btn lit-search-submit">検索</button>
			</div>
			<label class="lit-search-past">
				<input type="checkbox" name="lit_all" value="1"<?php echo $all ? ' checked' : ''; ?>>
				過去の日付も含める
			</label>
		</form>
		<div class="lit-search-output" aria-live="polite">
			<?php
			if ( '' !== $query ) {
				lc_render_search_results( $query, $all );
			}
			?>
		</div>
	</div>
	<?php
}

/**
 * The calendar: toolbar, day detail <dialog>, search block, month grid, legend.
 *
 * @param array $args 'month' (Y-m), 'date' (Y-m-d) — default from the query string;
 *                    'partial' => true for ?ajax=calendar (skips the search block, which the JS keeps).
 */
function lc_render_calendar( array $args = array() ) {
	$config = lc_config();
	$today  = lc_today();
	$range  = lc_range();

	$req_date  = isset( $args['date'] ) ? (string) $args['date'] : lc_get( 'lit_date', 10 );
	$req_month = isset( $args['month'] ) ? (string) $args['month'] : lc_get( 'lit_month', 7 );

	$selected       = lc_parse_date( $req_date );
	$date_requested = null !== $selected; // → the detail dialog starts open
	$selected       = $selected ? $selected : $today;
	$month          = lc_parse_date( $req_month, 'Y-m' );
	$month          = $month ? $month : $selected->modify( 'first day of this month' );

	$prev     = $month->modify( '-1 month' );
	$next     = $month->modify( '+1 month' );
	$has_prev = $range && $prev->format( 'Ym' ) >= substr( $range[0], 0, 6 );
	$has_next = $range && $next->format( 'Ym' ) <= substr( $range[1], 0, 6 );

	$sel_ymd      = $selected->format( 'Ymd' );
	$sel_day      = lc_get_day( $sel_ymd );
	$sel_in_range = $range && $sel_ymd >= $range[0] && $sel_ymd <= $range[1];
	$today_ymd    = $today->format( 'Ymd' );
	?>
	<div class="liturgy-calendar"
		data-month="<?php echo lc_h( $month->format( 'Y-m' ) ); ?>"
		data-endpoint="<?php echo lc_h( lc_url( array( 'ajax' => 'calendar' ) ) ); ?>">

		<div class="lit-toolbar">
			<nav class="lit-month-nav" aria-label="月の切り替え">
				<?php if ( $has_prev ) : ?>
					<a class="lit-nav lit-btn lit-btn-ghost" data-lit-focus="prev" href="<?php echo lc_h( lc_url( array( 'lit_month' => $prev->format( 'Y-m' ) ) ) ); ?>" rel="nofollow">‹ 前月</a>
				<?php else : ?>
					<span class="lit-nav lit-btn lit-btn-ghost is-disabled" aria-hidden="true">‹ 前月</span>
				<?php endif; ?>

				<h2 class="lit-month-title"><?php echo lc_h( $month->format( 'Y年n月' ) ); ?></h2>

				<?php if ( $has_next ) : ?>
					<a class="lit-nav lit-btn lit-btn-ghost" data-lit-focus="next" href="<?php echo lc_h( lc_url( array( 'lit_month' => $next->format( 'Y-m' ) ) ) ); ?>" rel="nofollow">翌月 ›</a>
				<?php else : ?>
					<span class="lit-nav lit-btn lit-btn-ghost is-disabled" aria-hidden="true">翌月 ›</span>
				<?php endif; ?>
			</nav>

			<form class="lit-date-form" method="get" action="<?php echo lc_h( lc_base_url() ); ?>">
				<label for="lit-date" class="lit-date-label">日付で検索</label>
				<input type="date" id="lit-date" name="lit_date" required
					value="<?php echo lc_h( $selected->format( 'Y-m-d' ) ); ?>"
					<?php if ( $range ) : ?>
					min="<?php echo lc_h( DateTimeImmutable::createFromFormat( 'Ymd', $range[0] )->format( 'Y-m-d' ) ); ?>"
					max="<?php echo lc_h( DateTimeImmutable::createFromFormat( 'Ymd', $range[1] )->format( 'Y-m-d' ) ); ?>"
					<?php endif; ?>>
				<button type="submit" class="lit-btn lit-date-submit">表示</button>
				<a class="lit-btn lit-btn-ghost" data-lit-focus="today" href="<?php echo lc_h( lc_url() ); ?>" rel="nofollow">今日</a>
			</form>
		</div>

		<dialog class="lit-detail" id="lit-detail" aria-labelledby="lit-detail-date"<?php echo $date_requested ? ' open' : ''; ?>>
			<div class="lit-detail-inner">
				<form method="dialog" class="lit-detail-close-form">
					<button type="submit" class="lit-detail-close" aria-label="閉じる">&times;</button>
				</form>
				<div class="lit-detail-body">
					<p class="lit-detail-date" id="lit-detail-date">
						<?php echo lc_h( $selected->format( 'Y年n月j日' ) . '（' . lc_weekday( $selected ) . '）' ); ?>
						<?php if ( $sel_ymd === $today_ymd ) : ?>
							<span class="lit-today-badge">今日</span>
						<?php endif; ?>
					</p>
					<?php if ( $sel_day['entries'] ) : ?>
						<ul class="lit-detail-list">
							<?php foreach ( $sel_day['entries'] as $entry ) : ?>
								<li class="lit-entry rank-<?php echo lc_h( $entry['rank'] ); ?>">
									<?php if ( $entry['label'] ) : ?>
										<span class="lit-badge"><?php echo lc_h( $entry['label'] ); ?></span>
									<?php endif; ?>
									<span class="lit-entry-title"><?php echo lc_h( $entry['title'] ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
						<?php if ( $sel_day['week'] ) : ?>
							<p class="lit-detail-week"><?php echo lc_h( $sel_day['week'] ); ?></p>
						<?php endif; ?>
					<?php elseif ( $sel_in_range ) : ?>
						<?php $weekday_label = lc_weekday_label( $sel_ymd ); ?>
						<ul class="lit-detail-list">
							<li class="lit-entry rank-weekday">
								<span class="lit-entry-title"><?php echo lc_h( $weekday_label ? $weekday_label : '平日' ); ?></span>
							</li>
						</ul>
						<p class="lit-empty">祝日・記念日の指定はありません。</p>
					<?php else : ?>
						<p class="lit-empty">
							この日付の暦は掲載されていません。
							<?php if ( $range ) : ?>
								<br>掲載期間：<?php echo lc_h( substr( $range[0], 0, 4 ) . '年' . (int) substr( $range[0], 4, 2 ) . '月〜' . substr( $range[1], 0, 4 ) . '年' . (int) substr( $range[1], 4, 2 ) . '月' ); ?>
							<?php endif; ?>
						</p>
					<?php endif; ?>
				</div>
			</div>
		</dialog>

		<?php
		if ( empty( $args['partial'] ) ) {
			lc_render_search_block();
		}
		?>

		<?php if ( ! $range ) : ?>
			<p class="lit-empty lit-empty-month">現在、暦データを取得できません。しばらくしてから再度お試しください。</p>
		<?php else : ?>
			<div class="lit-grid">
				<?php foreach ( array( '日', '月', '火', '水', '木', '金', '土' ) as $w => $label ) : ?>
					<div class="lit-weekday<?php echo 0 === $w ? ' is-sun' : ( 6 === $w ? ' is-sat' : '' ); ?>" aria-hidden="true"><?php echo lc_h( $label ); ?></div>
				<?php endforeach; ?>
				<?php
				$lead  = (int) $month->format( 'w' );
				$count = (int) $month->format( 't' );
				$trail = ( 7 - ( ( $lead + $count ) % 7 ) ) % 7;

				echo str_repeat( '<div class="lit-day is-blank" aria-hidden="true"></div>', $lead );

				for ( $n = 1; $n <= $count; $n++ ) :
					$date    = $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $n );
					$ymd     = $date->format( 'Ymd' );
					$dow     = (int) $date->format( 'w' );
					$day     = lc_get_day( $ymd );
					$primary = $day['entries'] ? $day['entries'][0] : null;

					$classes = array( 'lit-day' );
					if ( 0 === $dow ) {
						$classes[] = 'is-sun';
					} elseif ( 6 === $dow ) {
						$classes[] = 'is-sat';
					}
					if ( $ymd === $today_ymd ) {
						$classes[] = 'is-today';
					}
					if ( $ymd === $sel_ymd ) {
						$classes[] = 'is-selected';
					}
					$classes[] = $primary ? 'rank-' . $primary['rank'] : 'is-empty';
					?>
					<a class="<?php echo lc_h( implode( ' ', $classes ) ); ?>"
						data-lit-focus="<?php echo lc_h( $date->format( 'Y-m-d' ) ); ?>"
						href="<?php echo lc_h( lc_url( array( 'lit_month' => $month->format( 'Y-m' ), 'lit_date' => $date->format( 'Y-m-d' ) ) ) ); ?>"
						rel="nofollow"<?php echo $ymd === $today_ymd ? ' aria-current="date"' : ''; ?>>
						<span class="lit-day-num"><?php echo (int) $n; ?><span class="lit-day-dow">（<?php echo lc_h( lc_weekday( $date ) ); ?>）</span></span>
						<?php foreach ( $day['entries'] as $k => $entry ) : ?>
							<span class="<?php echo 0 === $k ? 'lit-day-main' : 'lit-day-sub'; ?>"><?php echo lc_h( $entry['title'] ); ?></span>
						<?php endforeach; ?>
					</a>
					<?php
				endfor;

				echo str_repeat( '<div class="lit-day is-blank" aria-hidden="true"></div>', $trail );
				?>
			</div>

			<ul class="lit-legend" aria-label="凡例">
				<li class="rank-solemnity"><span class="lit-badge">祭日</span></li>
				<li class="rank-sunday"><span class="lit-badge">主日</span></li>
				<li class="rank-feast"><span class="lit-badge">祝日</span></li>
				<li class="rank-memorial"><span class="lit-badge">記念日</span></li>
				<li class="rank-optional"><span class="lit-badge">任意の記念日</span></li>
			</ul>
			<?php if ( '' !== $config['source'] ) : ?>
				<p class="lit-source"><?php echo lc_h( $config['source'] ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Handle ?ajax=calendar / ?ajax=search (used by liturgy-calendar.js). Exits when it handled the request.
 */
function lc_handle_ajax() {
	$action = lc_get( 'ajax', 20 );
	if ( 'calendar' !== $action && 'search' !== $action ) {
		return;
	}
	ob_start();
	if ( 'calendar' === $action ) {
		lc_render_calendar(
			array(
				'month'   => lc_get( 'month', 7 ),
				'date'    => lc_get( 'date', 10 ),
				'partial' => true,
			)
		);
	} else {
		$query = lc_get( 'q' );
		if ( '' !== $query ) {
			lc_render_search_results( $query, '' !== lc_get( 'all' ) );
		}
	}
	$html = ob_get_clean();

	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: public, max-age=600' ); // responses without a date depend on "today"
	header( 'X-Content-Type-Options: nosniff' );
	echo json_encode( array( 'html' => $html ), JSON_UNESCAPED_UNICODE );
	exit;
}
