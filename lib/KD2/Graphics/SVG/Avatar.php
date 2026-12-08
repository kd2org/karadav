<?php
declare(strict_types=1);

namespace KD2\Graphics\SVG;

/**
 * PHP port of https://github.com/boringdesigners/boring-avatars/
 */
class Avatar
{
	static protected function hashCode(string $name): int
	{
		return hexdec(substr(md5($name), 0, 8));
	}

	static protected function getRandomColor(int $number, array $colors, int $range): string
	{
		return $colors[($number) % $range];
	}

	static protected function getUnit(int $number, int $range, int $index = 0): int
	{
		$value = $number % $range;

		if ($index && ((self::getDigit($number, $index) % 2) === 0)) {
			return -($value);
		}

		return $value;
	}

	static protected function getDigit(int $number, int $ntn): int
	{
		$a = intval($number / pow(10, $ntn));
		return (int)floor($a % 10);
	}

	static protected function getBoolean(int $number, int $ntn): bool
	{
		return (!((self::getDigit($number, $ntn)) % 2));
	}


	static protected function getAngle(int $x, int $y): float
	{
		return atan2($y, $x) * 180 / pi();
	}


	static protected function getContrast(string $hexcolor): string
	{
		// If a leading # is provided, remove it
		if (substr($hexcolor, 0, 1) === '#') {
			$hexcolor = substr($hexcolor, 1);
		}

		if (strlen($hexcolor) === 3) {
			$hexcolor = $hexcolor[0] . $hexcolor[0] . $hexcolor[1] . $hexcolor[1] . $hexcolor[2] . $hexcolor[2];
		}

		// Convert to RGB value
		$r = hexdec(substr($hexcolor, 0, 2));
		$g = hexdec(substr($hexcolor, 2, 2));
		$b = hexdec(substr($hexcolor, 4, 2));

		// Get YIQ ratio
		$yiq = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;

		// Check contrast
		return ($yiq >= 128) ? '#000000' : '#FFFFFF';
	}

	static public function identicon(string $str, int $width = 64, int $height = 64, int $padding = 2): string
	{
		// Make a 16 byte value
		$v = array_values(unpack('C16', md5($str, true)));

		$w = max(16, $width);
		$h = max(16, $height);

		// Area available inside the padding
		$iw = $w - 2 * $padding;
		$ih = $h - 2 * $padding;

		// Grid adapted to the aspect ratio: 5x5 for a square, 11x2 for 64x16, 3x10 for 16x64...
		$ratio = $iw / $ih;
		$cols = max(2, min(12, (int) round(5 * sqrt($ratio))));
		$rows = max(2, min(12, (int) round(5 / sqrt($ratio))));

		$cw = $iw / $cols;
		$ch = $ih / $rows;

		$n = fn(float $x): string => rtrim(rtrim(sprintf('%.2F', $x), '0'), '.'); // compact number

		// One hue per identicon (bytes 0-1), pattern bits come from bytes 2-15
		$hue = (($v[0] << 8) | $v[1]) % 360;

		$half = (int) ceil($cols / 2); // only the left half is generated, then mirrored
		$path = '';
		$k = 0;

		for ($row = 0; $row < $rows; $row++) {
			for ($col = 0; $col < $half; $col++, $k++) {
				// 112 bits available, wrap around if the grid needs more (never with the 12x12 cap)
				$bit = $k % 112;

				if (!(($v[2 + ($bit >> 3)] >> ($bit & 7)) & 1)) {
					continue;
				}

				// The middle column of an odd grid is not duplicated
				foreach (array_unique([$col, $cols - 1 - $col]) as $c) {
					$path .= sprintf('M%s %sh%sv%sh-%sz',
						$n($padding + $c * $cw), $n($padding + $row * $ch),
						$n($cw), $n($ch), $n($cw));
				}
			}
		}

		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">'
			. '<rect width="%d" height="%d" fill="#f0f0f0"/>'
			. '<path fill="hsl(%d,65%%,45%%)" d="%s"/></svg>',
			$w, $h, $w, $h, $w, $h, $hue, $path
		);
	}

	static public function beam(string $name, array $options = []): string
	{
		$colors = $options['colors'] ?? ['#0c9', '#9c0', '#6f0'];
		$w = intval($options['size'] ?? 36);
		$options['square'] ??= false;

		$size = 36;
		$numFromName = self::hashCode($name);
		$range = count($colors);
		$wrapperColor = self::getRandomColor($numFromName, $colors, $range);
		$preTranslateX = self::getUnit($numFromName, 10, 1);
		$wrapperTranslateX = $preTranslateX < 5 ? $preTranslateX + $size / 9 : $preTranslateX;
		$preTranslateY = self::getUnit($numFromName, 10, 2);
		$wrapperTranslateY = $preTranslateY < 5 ? $preTranslateY + $size / 9 : $preTranslateY;

		$faceColor = self::getContrast($wrapperColor);
		$backgroundColor = self::getRandomColor($numFromName + 13, $colors, $range);
		$wrapperRotate = self::getUnit($numFromName, 360);
		$wrapperScale = 1 + self::getUnit($numFromName, intval($size / 12)) / 10;
		$isMouthOpen = self::getBoolean($numFromName, 2);
		$isCircle = self::getBoolean($numFromName, 1);
		$eyeSpread = self::getUnit($numFromName, 5);
		$mouthSpread = self::getUnit($numFromName, 3);
		$faceRotate = self::getUnit($numFromName, 10, 3);
		$faceTranslateX = $wrapperTranslateX > $size / 6 ? $wrapperTranslateX / 2 : self::getUnit($numFromName, 6, 1);
		$faceTranslateY = $wrapperTranslateY > $size / 6 ? $wrapperTranslateY / 2 : self::getUnit($numFromName, 5, 2);

		$maskID = 'mask-' . md5($name);

		$rx1 = $options['square'] ? 0 : $size * 2;
		$rx2 = $isCircle ? $size : $size / 6;
		$rx3 = 1 + self::getUnit($numFromName, 6, 2);
		$half_size = $size / 2;
		$spread = 22 + $mouthSpread;

		if (!$isMouthOpen) {
			$mouth = "<path d=\"M13 {$spread}c4 2 8 2 12 0\" stroke=\"{$faceColor}\" fill=\"none\" strokeLinecap=\"round\" />";
		}
		else {
			$mouth = "<path d=\"M12,{$spread} a2,1.5 0 0,0 14,0\" fill=\"{$faceColor}\" />";
		}

		$x1 = 14 - $eyeSpread;
		$x2 = 20 + $eyeSpread;

		return <<<EOF
		<svg
			viewBox="0 0 {$size} {$size}"
			fill="none"
			role="img"
			xmlns="http://www.w3.org/2000/svg"
			width="{$w}"
			height="{$w}"
		>
			<mask id="{$maskID}" maskUnits="userSpaceOnUse" x="0" y="0" width="{$size}" height="{$size}">
				<rect width="{$size}" height="{$size}" rx="{$rx1}" fill="#FFFFFF" />
			</mask>
			<g mask="url('#{$maskID}')">
				<rect width="{$size}" height="{$size}" fill="{$backgroundColor}" />
				<rect
					x="0"
					y="0"
					width="{$size}"
					height="{$size}"
					transform="translate({$wrapperTranslateX} {$wrapperTranslateY}) rotate({$wrapperRotate} {$half_size} {$half_size}) scale({$wrapperScale})"
					fill="{$wrapperColor}"
					rx="{$rx2}"
				/>
				<g transform="translate({$faceTranslateX} {$faceTranslateY}) rotate({$faceRotate} $half_size $half_size)">
					{$mouth}
					<rect
						x="{$x1}"
						y="14"
						width="4"
						height="6"
						rx="{$rx3}"
						stroke="none"
						fill="{$faceColor}"
					/>
					<rect
						x="{$x2}"
						y="14"
						width="4"
						height="6"
						rx="{$rx3}"
						stroke="none"
						fill="{$faceColor}"
					/>
				</g>
			</g>
		</svg>
EOF;
	}
}
