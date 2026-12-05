<?php
/**
 * QR code encoder (no dependency).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal QR code encoder after ISO/IEC 18004 (owner decision M0: own
 * encoder, no library): byte mode, error correction level M (recommended
 * for QR payments), versions 1 to 15 (up to 412 bytes, far more than a
 * SPAYD string needs), Reed-Solomon over GF(256) with the polynomial
 * 0x11D, all eight masks scored with the four penalty rules, BCH-coded
 * format (0x537, mask 0x5412) and version information (0x1F25).
 *
 * Output: SVG (web page) or PNG (e-mail attachment), black on white with
 * the 4-module quiet zone.
 */
final class QrCode {

	public const MAX_VERSION = 15;

	/**
	 * Total codewords per version (index = version - 1).
	 */
	private const TOTAL = array( 26, 44, 70, 100, 134, 172, 196, 242, 292, 346, 404, 466, 532, 581, 655 );

	/**
	 * Error correction blocks of level M per version.
	 */
	private const BLOCKS = array( 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10 );

	/**
	 * Error correction codewords per block of level M per version.
	 */
	private const EC = array( 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24 );

	/**
	 * Alignment pattern centres per version.
	 */
	private const ALIGN = array(
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ),
		12 => array( 6, 32, 58 ),
		13 => array( 6, 34, 62 ),
		14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ),
	);

	/**
	 * Dark modules [row][column].
	 *
	 * @var list<list<bool>>
	 */
	private array $modules = array();

	/**
	 * Function pattern modules [row][column].
	 *
	 * @var list<list<bool>>
	 */
	private array $function = array();

	/**
	 * Side length in modules.
	 *
	 * @var int
	 */
	private int $size;

	/**
	 * Constructor.
	 *
	 * @param int $version Version 1-15.
	 * @param int $mask    Chosen mask 0-7.
	 */
	private function __construct( public readonly int $version, public int $mask = 0 ) {
		$this->size = 17 + 4 * $version;
	}

	/**
	 * Encodes bytes; null when they do not fit version 15.
	 *
	 * @param string   $data Bytes.
	 * @param int|null $mask Fixed mask (tests), null = best by penalty.
	 */
	public static function encode( string $data, ?int $mask = null ): ?self {
		$version = self::version_for( strlen( $data ) );
		if ( null === $version ) {
			return null;
		}
		$codewords = self::codewords( $data, $version );
		$best      = null;
		$score     = PHP_INT_MAX;
		foreach ( null === $mask ? range( 0, 7 ) : array( $mask ) as $candidate ) {
			$qr = new self( $version, $candidate );
			$qr->draw( $codewords );
			$penalty = $qr->penalty();
			if ( $penalty < $score ) {
				$score = $penalty;
				$best  = $qr;
			}
		}
		return $best;
	}

	/**
	 * Smallest version that holds the bytes in byte mode at level M.
	 *
	 * @param int $length Number of bytes.
	 */
	public static function version_for( int $length ): ?int {
		for ( $version = 1; $version <= self::MAX_VERSION; $version++ ) {
			$bits = 4 + ( $version < 10 ? 8 : 16 ) + 8 * $length;
			if ( $bits <= self::data_codewords( $version ) * 8 ) {
				return $version;
			}
		}
		return null;
	}

	/**
	 * Data codewords of a version at level M.
	 *
	 * @param int $version Version.
	 */
	public static function data_codewords( int $version ): int {
		return self::TOTAL[ $version - 1 ] - self::BLOCKS[ $version - 1 ] * self::EC[ $version - 1 ];
	}

	/**
	 * Side length in modules (without the quiet zone).
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Whether a module is dark.
	 *
	 * @param int $row    Row.
	 * @param int $column Column.
	 */
	public function dark( int $row, int $column ): bool {
		return $this->modules[ $row ][ $column ] ?? false;
	}

	/**
	 * Data and error correction codewords, interleaved.
	 *
	 * @param string $data    Bytes.
	 * @param int    $version Version.
	 * @return list<int>
	 */
	public static function codewords( string $data, int $version ): array {
		$bits     = '0100' . str_pad( decbin( strlen( $data ) ), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT );
		$capacity = self::data_codewords( $version ) * 8;
		// str_split( '' ) is array( '' ) before PHP 8.2.
		foreach ( '' === $data ? array() : str_split( $data ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits  .= str_repeat( '0', min( 4, $capacity - strlen( $bits ) ) );
		$bits  .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$bytes  = array_map( 'bindec', str_split( $bits, 8 ) );
		$needed = intdiv( $capacity, 8 ) - count( $bytes );
		for ( $i = 0; $i < $needed; $i++ ) {
			$bytes[] = 0 === $i % 2 ? 0xEC : 0x11;
		}
		return self::interleave( array_map( 'intval', $bytes ), $version );
	}

	/**
	 * Splits data codewords into blocks, adds error correction, interleaves.
	 *
	 * @param list<int> $data    Data codewords.
	 * @param int       $version Version.
	 * @return list<int>
	 */
	private static function interleave( array $data, int $version ): array {
		$blocks    = self::BLOCKS[ $version - 1 ];
		$ec_length = self::EC[ $version - 1 ];
		$short     = intdiv( self::TOTAL[ $version - 1 ], $blocks );
		$shorts    = $blocks - self::TOTAL[ $version - 1 ] % $blocks;
		$divisor   = self::rs_divisor( $ec_length );
		$parts     = array();
		$ecs       = array();
		$offset    = 0;
		for ( $i = 0; $i < $blocks; $i++ ) {
			$length  = $short - $ec_length + ( $i < $shorts ? 0 : 1 );
			$parts[] = array_slice( $data, $offset, $length );
			$ecs[]   = self::rs_remainder( $parts[ $i ], $divisor );
			$offset += $length;
		}
		$out = array();
		for ( $i = 0; $i <= $short - $ec_length; $i++ ) {
			foreach ( $parts as $part ) {
				if ( isset( $part[ $i ] ) ) {
					$out[] = $part[ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ec_length; $i++ ) {
			foreach ( $ecs as $ec ) {
				$out[] = $ec[ $i ];
			}
		}
		return $out;
	}

	/**
	 * Reed-Solomon generator polynomial (without the leading 1).
	 *
	 * @param int $degree Number of error correction codewords.
	 * @return list<int>
	 */
	public static function rs_divisor( int $degree ): array {
		$result                = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;
		$root                  = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[ $j ] = self::gf_multiply( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::gf_multiply( $root, 0x02 );
		}
		return $result;
	}

	/**
	 * Error correction codewords of a block.
	 *
	 * @param list<int> $data    Data codewords.
	 * @param list<int> $divisor Generator polynomial.
	 * @return list<int>
	 */
	public static function rs_remainder( array $data, array $divisor ): array {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $byte ) {
			$factor   = $byte ^ (int) array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coefficient ) {
				$result[ $i ] ^= self::gf_multiply( $coefficient, $factor );
			}
		}
		return $result;
	}

	/**
	 * Multiplication in GF(256) modulo x^8 + x^4 + x^3 + x^2 + 1.
	 *
	 * @param int $x Factor.
	 * @param int $y Factor.
	 */
	private static function gf_multiply( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z;
	}

	/**
	 * 15-bit format information of level M and a mask.
	 *
	 * @param int $mask Mask 0-7.
	 */
	public static function format_bits( int $mask ): int {
		$data = ( 0 << 3 ) | $mask; // Level M = 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		return ( ( $data << 10 ) | ( $rem & 0x3FF ) ) ^ 0x5412;
	}

	/**
	 * 18-bit version information (versions 7 and up).
	 *
	 * @param int $version Version.
	 */
	public static function version_bits( int $version ): int {
		$rem = $version;
		for ( $i = 0; $i < 12; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		return ( $version << 12 ) | ( $rem & 0xFFF );
	}

	/**
	 * Draws all patterns, the codewords and the mask.
	 *
	 * @param list<int> $codewords Interleaved codewords.
	 */
	private function draw( array $codewords ): void {
		$row            = array_fill( 0, $this->size, false );
		$this->modules  = array_fill( 0, $this->size, $row );
		$this->function = array_fill( 0, $this->size, $row );

		for ( $i = 0; $i < $this->size; $i++ ) {
			$this->set( 6, $i, 0 === $i % 2 );
			$this->set( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( 3, $this->size - 4 ), array( $this->size - 4, 3 ) ) as $centre ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$r = $centre[0] + $dy;
					$c = $centre[1] + $dx;
					if ( $r >= 0 && $r < $this->size && $c >= 0 && $c < $this->size ) {
						$distance = max( abs( $dx ), abs( $dy ) );
						$this->set( $r, $c, 2 !== $distance && 4 !== $distance );
					}
				}
			}
		}
		$centres = self::ALIGN[ $this->version ] ?? array();
		$last    = count( $centres ) - 1;
		foreach ( $centres as $i => $r ) {
			foreach ( $centres as $j => $c ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$ring = max( abs( $dx ), abs( $dy ) );
						$this->set( $r + $dy, $c + $dx, 1 !== $ring );
					}
				}
			}
		}
		$this->draw_format( 0 );
		if ( $this->version >= 7 ) {
			$bits = self::version_bits( $this->version );
			for ( $i = 0; $i < 18; $i++ ) {
				$dark = 1 === ( ( $bits >> $i ) & 1 );
				$a    = $this->size - 11 + $i % 3;
				$b    = intdiv( $i, 3 );
				$this->set( $b, $a, $dark );
				$this->set( $a, $b, $dark );
			}
		}

		// Codewords in the zigzag order, two columns at a time from the right.
		$bit   = 0;
		$total = count( $codewords ) * 8;
		for ( $right = $this->size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $this->size; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$c      = $right - $j;
					$upward = 0 === ( ( $right + 1 ) & 2 );
					$r      = $upward ? $this->size - 1 - $vert : $vert;
					if ( ! $this->function[ $r ][ $c ] && $bit < $total ) {
						$this->modules[ $r ][ $c ] = 1 === ( ( $codewords[ $bit >> 3 ] >> ( 7 - ( $bit & 7 ) ) ) & 1 );
						++$bit;
					}
				}
			}
		}

		for ( $r = 0; $r < $this->size; $r++ ) {
			for ( $c = 0; $c < $this->size; $c++ ) {
				if ( ! $this->function[ $r ][ $c ] && self::masked( $this->mask, $r, $c ) ) {
					$this->modules[ $r ][ $c ] = ! $this->modules[ $r ][ $c ];
				}
			}
		}
		$this->draw_format( $this->mask );
	}

	/**
	 * Draws both copies of the format information and the dark module.
	 *
	 * @param int $mask Mask.
	 */
	private function draw_format( int $mask ): void {
		$bits = self::format_bits( $mask );
		$bit  = static fn( int $i ): bool => 1 === ( ( $bits >> $i ) & 1 );
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set( $i, 8, $bit( $i ) );
		}
		$this->set( 7, 8, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 8, 7, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set( 8, 14 - $i, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set( 8, $this->size - 1 - $i, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set( $this->size - 15 + $i, 8, $bit( $i ) );
		}
		$this->set( $this->size - 8, 8, true );
	}

	/**
	 * Mask condition (row, column).
	 *
	 * @param int $mask Mask.
	 * @param int $r    Row.
	 * @param int $c    Column.
	 */
	private static function masked( int $mask, int $r, int $c ): bool {
		$value = match ( $mask ) {
			0       => ( $r + $c ) % 2,
			1       => $r % 2,
			2       => $c % 3,
			3       => ( $r + $c ) % 3,
			4       => ( intdiv( $r, 2 ) + intdiv( $c, 3 ) ) % 2,
			5       => ( $r * $c ) % 2 + ( $r * $c ) % 3,
			6       => ( ( $r * $c ) % 2 + ( $r * $c ) % 3 ) % 2,
			default => ( ( $r + $c ) % 2 + ( $r * $c ) % 3 ) % 2,
		};
		return 0 === $value;
	}

	/**
	 * Sets a function pattern module.
	 *
	 * @param int  $r    Row.
	 * @param int  $c    Column.
	 * @param bool $dark Dark.
	 */
	private function set( int $r, int $c, bool $dark ): void {
		$this->modules[ $r ][ $c ]  = $dark;
		$this->function[ $r ][ $c ] = true;
	}

	/**
	 * Penalty score of the symbol (lower is better).
	 */
	private function penalty(): int {
		$score = 0;
		$size  = $this->size;
		$lines = array();
		for ( $i = 0; $i < $size; $i++ ) {
			$row    = '';
			$column = '';
			for ( $j = 0; $j < $size; $j++ ) {
				$row    .= $this->modules[ $i ][ $j ] ? '1' : '0';
				$column .= $this->modules[ $j ][ $i ] ? '1' : '0';
			}
			$lines[] = $row;
			$lines[] = $column;
		}
		foreach ( $lines as $line ) {
			// Rule 1: runs of five or more modules of one colour.
			preg_match_all( '/0{5,}|1{5,}/', $line, $runs );
			foreach ( $runs[0] as $run ) {
				$score += 3 + strlen( $run ) - 5;
			}
			// Rule 3: finder-like patterns.
			$score += 40 * (int) preg_match_all( '/(?=10111010000|00001011101)/', $line );
		}
		$dark = 0;
		for ( $r = 0; $r < $size; $r++ ) {
			for ( $c = 0; $c < $size; $c++ ) {
				$dark += $this->modules[ $r ][ $c ] ? 1 : 0;
				// Rule 2: 2x2 blocks of one colour.
				if ( $r + 1 < $size && $c + 1 < $size ) {
					$v = $this->modules[ $r ][ $c ];
					if ( $v === $this->modules[ $r ][ $c + 1 ] && $v === $this->modules[ $r + 1 ][ $c ] && $v === $this->modules[ $r + 1 ][ $c + 1 ] ) {
						$score += 3;
					}
				}
			}
		}
		// Rule 4: balance of dark and light modules.
		$total  = $size * $size;
		$score += 10 * max( 0, intdiv( abs( $dark * 20 - $total * 10 ) + $total - 1, $total ) - 1 );
		return $score;
	}

	/**
	 * SVG markup (crisp squares, white quiet zone of 4 modules).
	 *
	 * @param string $title Accessible title.
	 */
	public function svg( string $title = '' ): string {
		$side = $this->size + 8;
		$path = '';
		for ( $r = 0; $r < $this->size; $r++ ) {
			for ( $c = 0; $c < $this->size; $c++ ) {
				if ( $this->modules[ $r ][ $c ] ) {
					$path .= 'M' . ( $c + 4 ) . ' ' . ( $r + 4 ) . 'h1v1h-1z';
				}
			}
		}
		$label = '' !== $title ? '<title>' . htmlspecialchars( $title, ENT_QUOTES | ENT_XML1, 'UTF-8' ) . '</title>' : '';
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $side . ' ' . $side . '" shape-rendering="crispEdges" role="img">' . $label . '<rect width="' . $side . '" height="' . $side . '" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
	}

	/**
	 * PNG image (1-bit greyscale) with $scale pixels per module.
	 *
	 * @param int $scale Pixels per module.
	 */
	public function png( int $scale = 8 ): string {
		$scale = max( 1, min( 20, $scale ) );
		$side  = ( $this->size + 8 ) * $scale;
		$raw   = '';
		for ( $y = 0; $y < $side; $y++ ) {
			$r    = intdiv( $y, $scale ) - 4;
			$line = '';
			for ( $x = 0; $x < $side; $x++ ) {
				$c     = intdiv( $x, $scale ) - 4;
				$line .= $r >= 0 && $c >= 0 && $r < $this->size && $c < $this->size && $this->modules[ $r ][ $c ] ? '0' : '1';
			}
			$line .= str_repeat( '1', ( 8 - strlen( $line ) % 8 ) % 8 );
			$raw  .= "\0";
			foreach ( str_split( $line, 8 ) as $byte ) {
				$raw .= chr( (int) bindec( $byte ) );
			}
		}
		$chunk = static function ( string $type, string $data ): string {
			return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		};
		return "\x89PNG\r\n\x1a\n"
			. $chunk( 'IHDR', pack( 'NNCCCCC', $side, $side, 1, 0, 0, 0, 0 ) )
			. $chunk( 'IDAT', (string) gzcompress( $raw, 9 ) )
			. $chunk( 'IEND', '' );
	}
}
