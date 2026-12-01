<?php
/**
 * 典礼暦 — standalone liturgical calendar (no WordPress required)
 *
 * Upload this folder to any PHP server (7.4+, mbstring) and open it in a browser.
 * Embed elsewhere with: <iframe src="https://example.com/liturgy-calendar/" style="width:100%;height:1400px;border:0"></iframe>
 * See README.md for details.
 */

/* =====================================================================
 * 設定 / Settings — edit here
 * ===================================================================== */

// 暦データ（Google カレンダーの公開 iCal / ICS アドレス）
$LIT_ICS_URL = 'https://calendar.google.com/calendar/ical/cbcj.info%40gmail.com/public/basic.ics';

// ページ見出し（'' で非表示）
$LIT_TITLE = '典礼暦';

// 他教区の記念日（「◯◯教区…」）は、この語を含むものだけ表示（'' ですべて表示）
$LIT_DIOCESE = '名古屋';

// 出典表示（'' で非表示）
$LIT_SOURCE = '出典：カトリック中央協議会「こよみ」';

// 暦データのキャッシュ時間（秒）と保存先（書き込めない場合はシステムの一時フォルダを使用）
$LIT_CACHE_TTL = 12 * 3600;
$LIT_CACHE_DIR = __DIR__ . '/cache';

// タイムゾーン（「今日」の判定に使用）
$LIT_TIMEZONE = 'Asia/Tokyo';

/* ===================================================================== */

require __DIR__ . '/lib.php';

lc_setup(
	array(
		'ics_url'   => $LIT_ICS_URL,
		'title'     => $LIT_TITLE,
		'diocese'   => $LIT_DIOCESE,
		'source'    => $LIT_SOURCE,
		'cache_ttl' => $LIT_CACHE_TTL,
		'cache_dir' => $LIT_CACHE_DIR,
		'timezone'  => $LIT_TIMEZONE,
	)
);

lc_handle_ajax(); // ?ajax=calendar / ?ajax=search → JSON, then exit

$asset = function ( $file ) {
	return lc_h( $file . '?v=' . @filemtime( __DIR__ . '/' . $file ) );
};
header( 'Content-Type: text/html; charset=utf-8' );
?>
<!doctype html>
<html lang="ja">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo lc_h( '' !== $LIT_TITLE ? $LIT_TITLE : '典礼暦' ); ?></title>
	<link rel="stylesheet" href="<?php echo $asset( 'liturgy-calendar.css' ); ?>">
</head>
<body>
	<main class="lit-app" id="lit-app">
		<?php if ( '' !== $LIT_TITLE ) : ?>
			<h1 class="lit-app-title"><?php echo lc_h( $LIT_TITLE ); ?></h1>
		<?php endif; ?>
		<?php lc_render_calendar(); ?>
	</main>
	<script src="<?php echo $asset( 'liturgy-calendar.js' ); ?>" defer></script>
</body>
</html>
