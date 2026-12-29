<?php
/**
 * Removes the hidden details of a photo (GPS location, camera, date, author, editing history) without touching the
 * picture itself. Works on the file's own structure, so no image extension is needed. The rotation of a JPEG is kept,
 * because phones store photos sideways and rely on it. A file that cannot be read this way is returned unchanged.
 */
class AiChatImageMeta
{
	public static function strip($bytes, $mime)
	{
		switch ($mime) {
			case 'image/jpeg':
				return self::jpeg($bytes) ?? $bytes;
			case 'image/png':
				return self::png($bytes) ?? $bytes;
			case 'image/webp':
				return self::webp($bytes) ?? $bytes;
			default:
				return $bytes;
		}
	}

	private static function jpeg($bytes)
	{
		if (strncmp($bytes, "\xFF\xD8", 2) !== 0) {
			return null;
		}
		$length = strlen($bytes);
		$kept = '';
		$rotation = 1;
		$at = 2;
		while ($at + 4 <= $length) {
			if ($bytes[$at] !== "\xFF") {
				return null;
			}
			$marker = ord($bytes[$at + 1]);
			if ($marker === 0xFF) { // fill byte
				$at++;
				continue;
			}
			if ($marker === 0xDA) { // the picture starts here
				// photos can hold more pictures after the end of the first one (previews, with their own details)
				$end = self::jpegEnd($bytes, $at);
				$exif = $rotation > 1 ? self::rotationSegment($rotation) : '';
				return "\xFF\xD8" . $exif . $kept . substr($bytes, $at, $end - $at);
			}
			$size = unpack('n', $bytes, $at + 2)[1];
			if ($size < 2 || $at + 2 + $size > $length) {
				return null;
			}
			$segment = substr($bytes, $at, $size + 2);
			$at += $size + 2;
			if ($marker === 0xE1 && substr($segment, 4, 6) === "Exif\0\0") {
				$rotation = self::rotation(substr($segment, 10)) ?: $rotation;
			}
			// kept: everything needed to draw the picture, JFIF (E0), colour profile (E2 ICC_PROFILE), Adobe colours (EE)
			$details = ($marker >= 0xE1 && $marker <= 0xEF && $marker !== 0xEE) || $marker === 0xFE;
			if (!$details || ($marker === 0xE2 && substr($segment, 4, 11) === 'ICC_PROFILE')) {
				$kept .= $segment;
			}
		}
		return null;
	}

	/** Position after the end marker of the picture whose first scan starts at $at */
	private static function jpegEnd($bytes, $at)
	{
		$length = strlen($bytes);
		while (($at = strpos($bytes, "\xFF", $at)) !== false && $at + 1 < $length) {
			$marker = ord($bytes[$at + 1]);
			if ($marker === 0xD9) {
				return $at + 2;
			}
			if ($marker === 0xFF) {
				$at++;
			} elseif ($marker === 0x00 || ($marker >= 0xD0 && $marker <= 0xD7)) { // picture data
				$at += 2;
			} elseif ($at + 4 <= $length) { // a header between two scans
				$at += 2 + unpack('n', $bytes, $at + 2)[1];
			} else {
				break;
			}
			if ($at >= $length) {
				break;
			}
		}
		return $length;
	}

	private static function rotation($tiff)
	{
		$order = substr($tiff, 0, 2);
		if (strlen($tiff) < 10 || ($order !== 'II' && $order !== 'MM')) {
			return null;
		}
		$short = $order === 'II' ? 'v' : 'n';
		$start = unpack($order === 'II' ? 'V' : 'N', $tiff, 4)[1];
		if ($start + 2 > strlen($tiff)) {
			return null;
		}
		$count = unpack($short, $tiff, $start)[1];
		for ($i = 0; $i < $count; $i++) {
			$entry = $start + 2 + $i * 12;
			if ($entry + 12 > strlen($tiff)) {
				return null;
			}
			if (unpack($short, $tiff, $entry)[1] === 0x0112) {
				$value = unpack($short, $tiff, $entry + 8)[1];
				return $value >= 1 && $value <= 8 ? $value : null;
			}
		}
		return null;
	}

	private static function rotationSegment($rotation)
	{
		$exif = "Exif\0\0" . 'MM' . pack('nNn', 42, 8, 1) . pack('nnNnn', 0x0112, 3, 1, $rotation, 0) . pack('N', 0);
		return "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
	}

	private static function png($bytes)
	{
		if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) !== 0) {
			return null;
		}
		$out = substr($bytes, 0, 8);
		$at = 8;
		while ($at + 12 <= strlen($bytes)) {
			$size = unpack('N', $bytes, $at)[1] + 12;
			if ($at + $size > strlen($bytes)) {
				return null;
			}
			$type = substr($bytes, $at + 4, 4);
			if (!in_array($type, ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
				$out .= substr($bytes, $at, $size);
			}
			$at += $size;
			if ($type === 'IEND') {
				return $out;
			}
		}
		return null;
	}

	private static function webp($bytes)
	{
		if (strncmp($bytes, 'RIFF', 4) !== 0 || substr($bytes, 8, 4) !== 'WEBP') {
			return null;
		}
		$out = '';
		$at = 12;
		while ($at + 8 <= strlen($bytes)) {
			$type = substr($bytes, $at, 4);
			$size = unpack('V', $bytes, $at + 4)[1];
			if ($at + 8 + $size > strlen($bytes)) {
				return null;
			}
			$chunk = str_pad(substr($bytes, $at, 8 + $size), 8 + $size + $size % 2, "\0");
			$at += 8 + $size + $size % 2;
			if ($type === 'EXIF' || $type === 'XMP ') {
				continue;
			}
			if ($type === 'VP8X' && $size >= 1) { // no longer say that these parts are there
				$chunk[8] = chr(ord($chunk[8]) & ~0x0C);
			}
			$out .= $chunk;
		}
		return $out === '' ? null : 'RIFF' . pack('V', strlen($out) + 4) . 'WEBP' . $out;
	}
}
