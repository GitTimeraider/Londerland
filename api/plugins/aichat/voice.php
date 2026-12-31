<?php

/**
 * Voice: speech to text for questions and text to speech for answers, through an OpenAI-compatible server
 * (/audio/transcriptions and /audio/speech). Recordings are passed on and never stored.
 *
 * Nothing can be hidden in sound, so in a chat with privacy mode on the server is only used when the admin says it may
 * have the real values. (The browser's own speech functions do not come through here; see main.js.)
 */
trait AiChatVoice
{
	// What browsers record, by content (not by the type they claim), with the extension speech servers want to see
	private static $voiceTypes = ['video/webm' => 'webm', 'audio/webm' => 'webm', 'audio/ogg' => 'ogg', 'video/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/mp4' => 'mp4', 'video/mp4' => 'mp4', 'audio/x-m4a' => 'm4a', 'video/quicktime' => 'mp4', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'video/x-matroska' => 'webm'];
	private static $voiceMaxBytes = 15728640;
	private static $voiceMaxAudio = 20971520;
	// Speech servers take about 4000 characters at a time; a long answer is read in parts
	private static $voicePart = 2500;

	private function _aiChatVoiceMode($direction)
	{
		return (string)($this->config['AICHAT-voice' . $direction . '-include'] ?? 'off');
	}

	/** [address, headers]. The chat server's key is only used at the chat server itself */
	private function _aiChatVoiceServer($path)
	{
		$own = trim((string)$this->config['AICHAT-voiceBaseUrl']);
		$key = trim((string)$this->config['AICHAT-voiceApiKey']);
		if ($own === '' && $key === '') {
			$key = trim((string)$this->config['AICHAT-apiKey']);
		}
		return [rtrim($own !== '' ? $own : trim((string)$this->config['AICHAT-baseUrl']), '/') . '/' . $path, $key !== '' ? ['Authorization: Bearer ' . $key] : []];
	}

	private function _aiChatVoicePrivateRefused($private)
	{
		if ($private && empty($this->config['AICHAT-voicePrivate-include'])) {
			$this->setAPIResponse('error', 'Privacy mode is on for this chat, and nothing can be hidden in sound. The admin can allow the voice server in privacy mode, or turn privacy mode off for this chat.', 403);
			return true;
		}
		return false;
	}

	/** [HTTP code, body, error]; no redirects, so the key and the recording stay with this server */
	private function _aiChatVoiceHttp($url, $headers, $body, $timeout)
	{
		$raw = '';
		$tooBig = false;
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $body,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_SSL_VERIFYPEER => (bool)$this->config['AICHAT-verifySSL'],
			CURLOPT_SSL_VERIFYHOST => $this->config['AICHAT-verifySSL'] ? 2 : 0,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$raw, &$tooBig) {
				$raw .= $chunk;
				$tooBig = strlen($raw) > self::$voiceMaxAudio;
				return $tooBig ? 0 : strlen($chunk);
			},
		]);
		$ok = curl_exec($curl);
		$code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		if ($ok === false) {
			return [$code, '', $tooBig ? 'The voice server sent too much' : 'The voice server cannot be reached: ' . curl_error($curl)];
		}
		if ($code < 200 || $code >= 300) {
			return [$code, '', str_replace('AI server', 'The voice server', $this->_aiChatUpstreamError(json_decode($raw, true), $raw, $code))];
		}
		return [$code, $raw, null];
	}

	/** Speech to text. The recording only exists as PHP's temporary upload, which is gone after this request */
	public function _aiChatTranscribe($request)
	{
		if ($this->_aiChatVoiceMode('Input') !== 'server') {
			$this->setAPIResponse('error', 'Dictation through the server is turned off', 403);
			return false;
		}
		$form = (array)$request->getParsedBody();
		if (!empty($form['chat'])) {
			$chat = $this->_aiChatFindChat($form['chat']);
			if (!$chat) {
				return false;
			}
			$private = $this->_aiChatPrivate($chat);
		} else {
			$private = isset($form['privacy']) ? filter_var($form['privacy'], FILTER_VALIDATE_BOOLEAN) : $this->_aiChatPrivacyDefault();
		}
		if ($this->_aiChatVoicePrivateRefused($private)) {
			return false;
		}
		$upload = $_FILES['audio'] ?? null;
		if (!is_array($upload) || !is_string($upload['tmp_name'] ?? null) || (int)$upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
			$this->setAPIResponse('error', 'The recording did not arrive', 400);
			return false;
		}
		if (filesize($upload['tmp_name']) > self::$voiceMaxBytes) {
			$this->setAPIResponse('error', 'The recording is too long', 413);
			return false;
		}
		$mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']) ?: '';
		if (!isset(self::$voiceTypes[$mime])) {
			$this->setAPIResponse('error', 'This is not a recording', 415);
			return false;
		}
		[$url, $headers] = $this->_aiChatVoiceServer('audio/transcriptions');
		[$code, $raw, $error] = $this->_aiChatVoiceHttp($url, $headers, [
			'file' => new CURLFile($upload['tmp_name'], $mime, 'recording.' . self::$voiceTypes[$mime]),
			'model' => trim((string)$this->config['AICHAT-voiceInputModel']) ?: 'whisper-1',
			'response_format' => 'json',
		], 120);
		$text = $error ? null : (json_decode($raw, true)['text'] ?? null);
		if (!is_string($text)) {
			$this->setLoggerChannel('AI Chat')->warning('Dictation failed: ' . ($error ?: 'no text in the answer'));
			$this->setAPIResponse('error', $error ?: 'The voice server gave no text', 502);
			return false;
		}
		return ['text' => trim(mb_substr($text, 0, 20000))];
	}

	/** An answer as someone would read it out: no code, tables, addresses or Markdown signs */
	public function _aiChatSpeakable($text)
	{
		$text = preg_replace('/<think>.*?<\/think>/s', '', (string)$text);
		$text = preg_replace('/^[ \t]*(```|~~~).*?(^[ \t]*\1[ \t]*$|\z)/ms', "\n", $text);
		$text = preg_replace('/^\s*\|.*\|\s*$/m', '', $text);
		$text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/', '$1', $text);
		$text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
		$text = preg_replace('/\s?\[\d+\]/', '', $text);
		$text = preg_replace('#https?://([^\s/]+)\S*#', '$1', $text);
		$text = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+/m', '', $text);
		$text = preg_replace('/^\s*([-*_]\s*){3,}$/m', '', $text);
		$text = str_replace(['**', '__', '~~', '`'], '', $text);
		$text = preg_replace('/(?<![\w*])\*([^*\n]+)\*(?![\w*])/', '$1', $text);
		return trim(preg_replace("/\n{2,}/", "\n", preg_replace('/[ \t]+/', ' ', $text)));
	}

	private function _aiChatSpeechParts($text)
	{
		$parts = [];
		$current = '';
		foreach (preg_split('/(?<=[.!?:;])\s+|\n+/u', $text) ?: [] as $sentence) {
			foreach (mb_str_split($sentence, self::$voicePart) as $piece) {
				if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 1 > self::$voicePart) {
					$parts[] = $current;
					$current = '';
				}
				$current .= ($current === '' ? '' : ' ') . $piece;
			}
		}
		if (trim($current) !== '') {
			$parts[] = $current;
		}
		return $parts;
	}

	/**
	 * Text to speech for one part of an answer in the user's own chat: [audio, number of parts], or false. The browser
	 * names a message, not a text, so this cannot be used to have anything else spoken at the admin's cost.
	 */
	public function _aiChatSpeech($messageId, $data)
	{
		if ($this->_aiChatVoiceMode('Output') !== 'server') {
			$this->setAPIResponse('error', 'Reading aloud through the server is turned off', 403);
			return false;
		}
		$message = $this->processQueries([['function' => 'fetch', 'query' => ['SELECT `chat_id`, `content` FROM `AICHAT-messages` WHERE `id` = ? AND `role` = ?', (int)$messageId, 'assistant']]]);
		$chat = $message ? $this->_aiChatFindChat($message['chat_id']) : false;
		if (!$chat) {
			$this->setAPIResponse('error', 'Message not found', 404);
			return false;
		}
		if ($this->_aiChatVoicePrivateRefused($this->_aiChatPrivate($chat))) {
			return false;
		}
		$parts = $this->_aiChatSpeechParts($this->_aiChatSpeakable($message['content']));
		$part = is_scalar($data['part'] ?? 0) ? (int)($data['part'] ?? 0) : 0;
		if (!isset($parts[$part])) {
			$this->setAPIResponse('error', 'There is nothing to read aloud here', 422);
			return false;
		}
		[$url, $headers] = $this->_aiChatVoiceServer('audio/speech');
		[$code, $audio, $error] = $this->_aiChatVoiceHttp($url, array_merge($headers, ['Content-Type: application/json']), json_encode([
			'model' => trim((string)$this->config['AICHAT-voiceOutputModel']) ?: 'tts-1',
			'voice' => trim((string)$this->config['AICHAT-voiceName']) ?: 'alloy',
			'input' => $parts[$part],
			'response_format' => 'mp3',
		], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 120);
		if ($error || $audio === '') {
			$this->setLoggerChannel('AI Chat')->warning('Reading aloud failed: ' . ($error ?: 'empty answer'));
			$this->setAPIResponse('error', $error ?: 'The voice server gave no sound', 502);
			return false;
		}
		return [$audio, count($parts)];
	}
}
