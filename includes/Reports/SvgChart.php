<?php
/**
 * Server-rendered SVG column chart.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * One series of columns from a shared baseline, no external library and
 * no script (spec 11). Columns are at most 24 px wide with a 4 px rounded
 * end and a 2 px gap; gridlines are hairlines; every column is focusable
 * and carries its value as a tooltip and an accessible name. The same
 * numbers are offered as a table next to the chart.
 */
final class SvgChart {

	private const WIDTH  = 720;
	private const HEIGHT = 240;
	private const LEFT   = 64;
	private const RIGHT  = 8;
	private const TOP    = 12;
	private const BOTTOM = 28;

	/**
	 * Column chart.
	 *
	 * @param list<array{label: string, value: int, title: string}> $points Points (value in haléře or count).
	 * @param \Closure(int): string                                 $axis   Formats a tick value.
	 * @param string                                                $name   Accessible name of the chart.
	 */
	public static function columns( array $points, \Closure $axis, string $name ): string {
		$plot_w = self::WIDTH - self::LEFT - self::RIGHT;
		$plot_h = self::HEIGHT - self::TOP - self::BOTTOM;
		$max    = 0;
		foreach ( $points as $point ) {
			$max = max( $max, $point['value'] );
		}
		$ticks = self::ticks( $max );
		$top   = (int) end( $ticks );
		$count = max( 1, count( $points ) );
		$slot  = $plot_w / $count;
		$bar   = min( 24.0, max( 1.0, $slot - 2 ) );

		$svg = '<svg class="dcz-chart" viewBox="0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '" role="img" aria-label="' . esc_attr( $name ) . '" xmlns="http://www.w3.org/2000/svg">';
		foreach ( $ticks as $tick ) {
			$y    = self::TOP + $plot_h - ( $top > 0 ? $plot_h * $tick / $top : 0 );
			$svg .= '<line class="dcz-chart-grid" x1="' . self::LEFT . '" x2="' . ( self::WIDTH - self::RIGHT ) . '" y1="' . self::n( $y ) . '" y2="' . self::n( $y ) . '"/>';
			$svg .= '<text class="dcz-chart-axis" x="' . ( self::LEFT - 6 ) . '" y="' . self::n( $y + 4 ) . '" text-anchor="end">' . esc_html( $axis( $tick ) ) . '</text>';
		}
		$every = max( 1, (int) ceil( $count / 8 ) );
		foreach ( $points as $i => $point ) {
			$x      = self::LEFT + $slot * $i + ( $slot - $bar ) / 2;
			$height = $top > 0 ? $plot_h * $point['value'] / $top : 0;
			$base   = self::TOP + $plot_h;
			$svg   .= '<g class="dcz-chart-mark" tabindex="0" role="img" aria-label="' . esc_attr( $point['title'] ) . '"><title>' . esc_html( $point['title'] ) . '</title>';
			// Hit target: the whole slot height, wider than the mark.
			$svg .= '<rect class="dcz-chart-hit" x="' . self::n( self::LEFT + $slot * $i ) . '" y="' . self::TOP . '" width="' . self::n( $slot ) . '" height="' . $plot_h . '"/>';
			if ( $height > 0 ) {
				$svg .= '<path class="dcz-chart-bar" d="' . self::bar_path( $x, $base, $bar, max( 1.0, $height ) ) . '"/>';
			}
			$svg .= '</g>';
			if ( 0 === $i % $every || $count - 1 === $i ) {
				$svg .= '<text class="dcz-chart-axis" x="' . self::n( $x + $bar / 2 ) . '" y="' . ( self::HEIGHT - 8 ) . '" text-anchor="middle">' . esc_html( $point['label'] ) . '</text>';
			}
		}
		$svg .= '<line class="dcz-chart-base" x1="' . self::LEFT . '" x2="' . ( self::WIDTH - self::RIGHT ) . '" y1="' . ( self::TOP + $plot_h ) . '" y2="' . ( self::TOP + $plot_h ) . '"/>';
		return $svg . '</svg>';
	}

	/**
	 * Column with a rounded data end and a square foot on the baseline.
	 *
	 * @param float $x      Left.
	 * @param float $base   Baseline y.
	 * @param float $width  Width.
	 * @param float $height Height.
	 */
	public static function bar_path( float $x, float $base, float $width, float $height ): string {
		$r   = min( 4.0, $width / 2, $height );
		$top = $base - $height;
		return 'M' . self::n( $x ) . ' ' . self::n( $base )
			. 'V' . self::n( $top + $r )
			. 'Q' . self::n( $x ) . ' ' . self::n( $top ) . ' ' . self::n( $x + $r ) . ' ' . self::n( $top )
			. 'H' . self::n( $x + $width - $r )
			. 'Q' . self::n( $x + $width ) . ' ' . self::n( $top ) . ' ' . self::n( $x + $width ) . ' ' . self::n( $top + $r )
			. 'V' . self::n( $base ) . 'Z';
	}

	/**
	 * "Nice" ticks from 0 to at least the maximum (1, 2 or 5 × 10^n steps).
	 *
	 * @param int $max Largest value.
	 * @return list<int>
	 */
	public static function ticks( int $max ): array {
		if ( $max <= 0 ) {
			return array( 0, 100 );
		}
		$raw  = $max / 4;
		$exp  = 10 ** (int) floor( log10( $raw ) );
		$step = $exp;
		foreach ( array( 1, 2, 5, 10 ) as $factor ) {
			if ( $factor * $exp >= $raw ) {
				$step = $factor * $exp;
				break;
			}
		}
		$step  = max( 1, (int) $step );
		$ticks = array();
		for ( $value = 0; $value < $max + $step; $value += $step ) {
			$ticks[] = $value;
		}
		return $ticks;
	}

	/**
	 * Compact number for coordinates.
	 *
	 * @param float $value Value.
	 */
	private static function n( float $value ): string {
		return rtrim( rtrim( number_format( $value, 1, '.', '' ), '0' ), '.' );
	}

	/**
	 * Chart styles for the admin page (scoped, roles as custom properties).
	 */
	public static function css(): string {
		return '.dcz-viz{--surface-1:#ffffff;--text-primary:#1d2327;--text-secondary:#646970;--grid:#e6e6e6;--series-1:#257de0;--focus:#1d2327}'
			. '.dcz-chart{display:block;width:100%;max-width:720px;height:auto;background:var(--surface-1)}'
			. '.dcz-chart-grid{stroke:var(--grid);stroke-width:1;shape-rendering:crispEdges}'
			. '.dcz-chart-base{stroke:var(--text-secondary);stroke-width:1;shape-rendering:crispEdges}'
			. '.dcz-chart-axis{fill:var(--text-secondary);font-size:11px}'
			. '.dcz-chart-bar{fill:var(--series-1)}'
			. '.dcz-chart-hit{fill:transparent}'
			. '.dcz-chart-mark:hover .dcz-chart-hit,.dcz-chart-mark:focus .dcz-chart-hit{fill:rgba(37,125,224,.08)}'
			. '.dcz-chart-mark:focus{outline:none}.dcz-chart-mark:focus-visible .dcz-chart-hit{stroke:var(--focus);stroke-width:2}'
			. '.dcz-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;margin:16px 0}'
			. '.dcz-kpi{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:12px 14px}'
			. '.dcz-kpi-label{color:var(--text-secondary);font-size:12px;margin:0}'
			. '.dcz-kpi-value{color:var(--text-primary);font-size:22px;font-weight:600;margin:4px 0 2px}'
			. '.dcz-kpi-change{color:var(--text-secondary);font-size:12px;margin:0}'
			. '.dcz-report-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px}'
			. '.dcz-inline-form{display:inline-block;margin:0 4px 8px 0}';
	}
}
