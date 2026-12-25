<?php
/**
 * Карточки превью ссылок: своя картинка 1200×630 для каждой страницы и на каждом языке.
 *
 * Основа — images/og.png: у неё закрашивается левая часть с именем, и на это место пишутся
 * адрес, заголовок и подпись. Лицо и нижняя строка остаются, поэтому новая og.png меняет все карточки.
 *
 * Картинка рисуется при первом открытии страницы и лежит в uploads/og/. В имени файла — хэш того,
 * что на ней написано: сменился заголовок — сменился адрес, и мессенджер не покажет старую из кэша.
 *
 * GD не читает woff2, поэтому в fonts/ лежат те же шрифты в otf и ttf (JetBrains Mono — только
 * латиница и кириллица).
 */

declare( strict_types=1 );

// Увеличить, если изменилось само оформление карточки: тогда перерисуются все.
const MRAKELLS_CARD_VERSION = 1;

/**
 * Что написано на карточке текущей страницы. Null — своей карточки нет, подойдёт общая.
 *
 * @return array{key: string, path: string, title: string, note: string}|null
 */
function mrakells_card_data(): ?array {
	$object = get_queried_object();

	// У главной общая карточка и есть своя. Черновик в предпросмотре картинок не плодит.
	if ( is_front_page() || is_404() || is_preview() ) {
		return null;
	}

	$note = mrakells_owner()['name'];

	if ( is_home() ) {
		$key = 'blog';
		$url = (string) get_permalink( (int) get_option( 'page_for_posts' ) );
	} elseif ( is_singular() && $object instanceof WP_Post ) {
		$key = 'post-' . $object->ID;
		$url = (string) get_permalink( $object );

		if ( 'post' === $object->post_type ) {
			// Дата по UTC, как в разметке самой страницы.
			$note = get_post_time( 'Y-m-d', true, $object ) . ' · ' . $note;
		}
	} elseif ( $object instanceof WP_Term ) {
		$key = 'term-' . $object->term_id;
		$url = (string) get_term_link( $object );
	} else {
		return null;
	}

	return array(
		'key'   => $key . '-' . mrakells_lang(),
		'path'  => '~' . untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ),
		'title' => mrakells_share_title(),
		'note'  => $note,
	);
}

/**
 * Адрес карточки текущей страницы; рисует её, если готовой ещё нет.
 * Пустая строка — карточки нет или нарисовать её не вышло.
 */
function mrakells_card_url(): string {
	static $url = null;

	if ( null !== $url ) {
		return $url;
	}

	$url  = '';
	$data = mrakells_card_data();

	if ( null === $data || ! function_exists( 'imagettftext' ) ) {
		return $url;
	}

	$base    = get_theme_file_path( 'images/og.png' );
	$uploads = wp_get_upload_dir();
	$dir     = $uploads['basedir'] . '/og';
	$hash    = substr( md5( (string) wp_json_encode( array( MRAKELLS_CARD_VERSION, md5_file( $base ), $data ) ) ), 0, 10 );
	$name    = $data['key'] . '-' . $hash . '.png';

	if ( ! is_file( $dir . '/' . $name ) ) {
		if ( ! wp_mkdir_p( $dir ) || ! mrakells_card_draw( $data, $base, $dir . '/' . $name ) ) {
			return $url;
		}

		// Прежние карточки этой же страницы больше никому не нужны.
		foreach ( (array) glob( $dir . '/' . $data['key'] . '-*.png' ) as $old ) {
			if ( basename( (string) $old ) !== $name ) {
				wp_delete_file( (string) $old );
			}
		}
	}

	$url = $uploads['baseurl'] . '/og/' . $name;

	return $url;
}

/**
 * Ширина строки в пикселях. GD принимает размер шрифта в пунктах при 96 dpi, отсюда 0.75.
 */
function mrakells_card_width( string $text, string $font, int $size ): int {
	$box = imagettfbbox( $size * 0.75, 0, $font, $text );

	return $box ? $box[2] - $box[0] : 0;
}

/**
 * Разбивает заголовок на строки по словам. Слово длиннее строки остаётся целым.
 *
 * @return string[]
 */
function mrakells_card_wrap( string $text, string $font, int $size, int $width ): array {
	$lines = array();
	$line  = '';

	foreach ( (array) preg_split( '/\s+/u', trim( $text ) ) as $word ) {
		$next = '' === $line ? (string) $word : $line . ' ' . $word;

		if ( '' !== $line && mrakells_card_width( $next, $font, $size ) > $width ) {
			$lines[] = $line;
			$line    = (string) $word;
		} else {
			$line = $next;
		}
	}

	$lines[] = $line;

	return $lines;
}

/**
 * Обрезает строку с многоточием, чтобы она поместилась по ширине.
 */
function mrakells_card_fit( string $text, string $font, int $size, int $width ): string {
	if ( mrakells_card_width( $text, $font, $size ) <= $width ) {
		return $text;
	}

	while ( '' !== $text && mrakells_card_width( $text . '…', $font, $size ) > $width ) {
		$text = mb_substr( $text, 0, -1 );
	}

	return rtrim( $text ) . '…';
}

/**
 * Рисует карточку в файл.
 *
 * @param array{key: string, path: string, title: string, note: string} $data
 */
function mrakells_card_draw( array $data, string $base, string $file ): bool {
	$image = imagecreatefrompng( $base );

	if ( ! $image ) {
		return false;
	}

	imagepalettetotruecolor( $image );

	$pixel = get_theme_file_path( 'fonts/DepartureMono-Regular.otf' );
	$mono  = get_theme_file_path( 'fonts/JetBrainsMono-Regular.ttf' );
	$color = static fn ( int $hex ): int => (int) imagecolorallocate( $image, $hex >> 16, ( $hex >> 8 ) & 255, $hex & 255 );

	// Те же цвета, что в @theme в src/css/app.css.
	$bg     = $color( 0x0a0c0f );
	$fg     = $color( 0xd7dde3 );
	$bright = $color( 0xeef3f7 );
	$muted  = $color( 0x7c8794 );
	$accent = $color( 0x5ff5f5 );
	$shade  = $color( 0x123b3e );

	$left  = 80;
	$width = 710; // До лица, которое начинается с 834-го пикселя.

	imagefilledrectangle( $image, 0, 120, 820, 500, $bg );

	// Пиксельный шрифт чёткий только на размерах, кратных 11. Берётся самый крупный, который помещается.
	foreach ( array( 77, 66, 55, 44, 33 ) as $size ) {
		$lines  = mrakells_card_wrap( $data['title'], $pixel, $size, $width );
		$widest = max( array_map( static fn ( string $line ): int => mrakells_card_width( $line, $pixel, $size ), $lines ) );

		if ( $widest <= $width && count( $lines ) * $size * 1.2 <= 240 ) {
			break;
		}
	}

	$step  = (int) round( $size * 1.2 );
	$lines = array_slice( $lines, 0, max( 1, intdiv( 240, $step ) ) );
	$text  = count( $lines ) * $step;
	$y     = (int) round( 317 - ( 26 + 34 + $text + 26 + 28 ) / 2 ); // 317 — середина лица: блок стоит по его центру.

	// Адрес страницы.
	$y += 26;
	imagettftext( $image, 26 * 0.75, 0, $left, $y, $accent, $mono, '$' );
	imagettftext( $image, 26 * 0.75, 0, $left + 31, $y, $muted, $mono, mrakells_card_fit( $data['path'], $mono, 26, $width - 31 ) );
	$y += 34;

	// Заголовок с тенью, как на сайте. Отрицательный цвет выключает сглаживание — пиксели остаются ровными.
	$shift = intdiv( $size, 11 );

	foreach ( $lines as $line ) {
		$line     = mrakells_card_fit( $line, $pixel, $size, $width );
		$baseline = $y + (int) round( $size * 0.9 );
		imagettftext( $image, $size * 0.75, 0, $left + $shift, $baseline + $shift, -$shade, $pixel, $line );
		imagettftext( $image, $size * 0.75, 0, $left, $baseline, -$bright, $pixel, $line );
		$y += $step;
	}

	// Подпись.
	imagettftext( $image, 28 * 0.75, 0, $left, $y + 26 + 24, $fg, $mono, mrakells_card_fit( $data['note'], $mono, 28, $width ) );

	// Сначала во временный файл: страницу могут открыть двое сразу, и никто не должен получить половину картинки.
	$temp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

	if ( ! imagepng( $image, $temp, 9 ) || ! rename( $temp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $temp );

		return false;
	}

	return true;
}
