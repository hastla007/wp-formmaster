<?php
/**
 * WCAG contrast helpers for the accent color of the base styles (REV-FC-22).
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Frontend;

final class Contrast {

	/** Text color on light accent colors (same as --fc-text of the base styles). */
	public const DARK = '#1d2327';

	public const LIGHT = '#ffffff';

	/** Minimum contrast for normal text (WCAG 2.2, 1.4.3 AA). */
	public const MINIMUM = 4.5;

	/** Relative luminance of a #rgb or #rrggbb color (WCAG 2.2 definition). */
	public static function luminance( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			return 0.0;
		}
		$channel = static function ( string $part ): float {
			$c = hexdec( $part ) / 255;
			return $c <= 0.04045 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		return 0.2126 * $channel( substr( $hex, 0, 2 ) ) + 0.7152 * $channel( substr( $hex, 2, 2 ) ) + 0.0722 * $channel( substr( $hex, 4, 2 ) );
	}

	/** Contrast ratio between two colors (1 to 21). */
	public static function ratio( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/** White or dark text, whichever is easier to read on $background. */
	public static function text_color( string $background ): string {
		return self::ratio( $background, self::LIGHT ) >= self::ratio( $background, self::DARK ) ? self::LIGHT : self::DARK;
	}

	/** Contrast of the better text color on $background. */
	public static function best_ratio( string $background ): float {
		return self::ratio( $background, self::text_color( $background ) );
	}
}
