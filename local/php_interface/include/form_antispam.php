<?php
/**
 * Антиспам-проверки для публичных AJAX-форм (mail.php / mail2.php / callme.php).
 */

if (!function_exists('formAntispamClientIp')) {
	function formAntispamClientIp(): string
	{
		$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			$parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
			$forwarded = trim($parts[0]);
			if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
				$ip = $forwarded;
			}
		}
		return $ip !== '' ? $ip : 'unknown';
	}
}

if (!function_exists('formAntispamNormalizePhone')) {
	function formAntispamNormalizePhone(string $phone): string
	{
		return preg_replace('/\D+/', '', $phone) ?? '';
	}
}

if (!function_exists('formAntispamIsValidRuPhone')) {
	/**
	 * РФ: 11 цифр, начинается с 7 или 8 (в т.ч. 8 800...).
	 */
	function formAntispamIsValidRuPhone(string $phone): bool
	{
		$digits = formAntispamNormalizePhone($phone);
		if (strlen($digits) === 10 && $digits[0] === '9') {
			$digits = '7' . $digits;
		}
		return (bool)preg_match('/^[78]\d{10}$/', $digits);
	}
}

if (!function_exists('formAntispamIsValidEmail')) {
	function formAntispamIsValidEmail(string $email): bool
	{
		$email = trim($email);
		if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return false;
		}
		$local = explode('@', $email, 2)[0] ?? '';
		// типичный спам: c.h.az.it.ic.op.el.an.d.35@gmail.com
		if (substr_count($local, '.') >= 4) {
			return false;
		}
		return true;
	}
}

if (!function_exists('formAntispamLooksLikeGarbageText')) {
	/**
	 * Латинский «мусор» без пробелов: Ckeol / FGizlukFHlTXFooxNx.
	 */
	function formAntispamLooksLikeGarbageText(string $text): bool
	{
		$text = trim($text);
		if ($text === '') {
			return false;
		}
		if (preg_match('/[а-яёА-ЯЁ]/u', $text)) {
			return false;
		}
		if (preg_match('/\s/u', $text)) {
			return false;
		}
		return (bool)preg_match('/^[A-Za-z0-9]{5,40}$/', $text);
	}
}

if (!function_exists('formAntispamHasBlockedContent')) {
	function formAntispamHasBlockedContent(string $message, string $profile = 'default'): bool
	{
		$text = mb_strtolower($message, 'UTF-8');
		$words = [
			'осаго',
			'ипотек',
			'страхован',
			'страхование',
			'полис',
			'подбор кредита',
			'расчёт полиса',
			'расчет полиса',
			'оформление осаго',
			'сравнить компании',
		];
		if ($profile === 'governor') {
			$words[] = 'лизинг';
		}
		foreach ($words as $word) {
			if (mb_strpos($text, $word) !== false) {
				return true;
			}
		}
		return false;
	}
}

if (!function_exists('formAntispamRateLimitHit')) {
	/**
	 * Не больше $max заявок с IP за $windowSec.
	 * @return true если лимит превышен
	 */
	function formAntispamRateLimitHit(string $bucket, int $max = 3, int $windowSec = 3600): bool
	{
		$ip = formAntispamClientIp();
		$key = 'form_rl_' . $bucket . '_' . md5($ip);
		$now = time();
		$hits = [];

		if (!empty($_SESSION[$key]) && is_array($_SESSION[$key])) {
			foreach ($_SESSION[$key] as $ts) {
				$ts = (int)$ts;
				if ($ts > $now - $windowSec) {
					$hits[] = $ts;
				}
			}
		}

		if (count($hits) >= $max) {
			$_SESSION[$key] = $hits;
			return true;
		}

		$hits[] = $now;
		$_SESSION[$key] = $hits;
		return false;
	}
}

if (!function_exists('formAntispamValidate')) {
	/**
	 * @param array $opts
	 *  - strict (bool): honeypot + form_ts + policy обязательны
	 *  - require_policy (bool)
	 *  - blocklist_profile (string): default|governor
	 *  - check_garbage (bool)
	 * @return string|null код причины отказа или null если ок
	 */
	function formAntispamValidate(array $post, array $opts = []): ?string
	{
		$strict = !empty($opts['strict']);
		$requirePolicy = array_key_exists('require_policy', $opts)
			? (bool)$opts['require_policy']
			: $strict;
		$profile = (string)($opts['blocklist_profile'] ?? 'default');
		$checkGarbage = array_key_exists('check_garbage', $opts)
			? (bool)$opts['check_garbage']
			: true;
		$minSeconds = (int)($opts['min_seconds'] ?? 3);
		$maxSeconds = (int)($opts['max_seconds'] ?? 86400);

		$honeypot = trim((string)($post['company_url'] ?? $post['website'] ?? ''));
		if ($honeypot !== '') {
			return 'honeypot';
		}

		$formTs = (int)($post['form_ts'] ?? 0);
		if ($strict || $formTs > 0) {
			if ($formTs <= 0) {
				return 'form_ts_missing';
			}
			$age = time() - $formTs;
			if ($age < $minSeconds) {
				return 'too_fast';
			}
			if ($age > $maxSeconds) {
				return 'form_ts_expired';
			}
		}

		if ($requirePolicy) {
			$policy = $post['agree_policy'] ?? null;
			$pdn = $post['agree_pdn'] ?? null;
			if (empty($policy) || empty($pdn)) {
				return 'policy_required';
			}
		}

		$name = trim((string)($post['name'] ?? ''));
		$phone = trim((string)($post['phone'] ?? ''));
		$email = trim((string)($post['email'] ?? ''));
		$message = trim((string)($post['message'] ?? ''));
		$company = trim((string)($post['company'] ?? ''));

		if ($name === '' || $phone === '' || $email === '') {
			return 'empty_required_fields';
		}

		if (!formAntispamIsValidRuPhone($phone)) {
			return 'invalid_phone';
		}

		if (!formAntispamIsValidEmail($email)) {
			return 'invalid_email';
		}

		if ($checkGarbage) {
			$companyCore = trim((string)preg_replace('/\s+(LLC|Ltd|Inc|GmbH)\.?$/i', '', $company));
			$garbageScore = 0;
			if (formAntispamLooksLikeGarbageText($name)) {
				$garbageScore++;
			}
			if ($message !== '' && formAntispamLooksLikeGarbageText($message)) {
				$garbageScore++;
			}
			if ($companyCore !== '' && formAntispamLooksLikeGarbageText($companyCore)) {
				$garbageScore++;
			}
			// Одно латинское имя (John) не режем; типичный спам даёт 2+ поля-мусора
			if ($garbageScore >= 2) {
				return 'garbage_text';
			}
		}

		if ($message !== '' && formAntispamHasBlockedContent($message, $profile)) {
			return 'blocked_content';
		}

		return null;
	}
}

if (!function_exists('formAntispamRateLimitHitFile')) {
	/**
	 * Лимит по IP в файле: бот без cookie не обходит session.
	 * @return true если лимит превышен
	 */
	function formAntispamRateLimitHitFile(string $bucket, int $max = 3, int $windowSec = 3600): bool
	{
		$ip = formAntispamClientIp();
		$dir = rtrim(sys_get_temp_dir(), '/') . '/invest_form_rl';
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			return formAntispamRateLimitHit($bucket, $max, $windowSec);
		}

		$file = $dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '', $bucket) . '_' . md5($ip) . '.json';
		$now = time();
		$fp = @fopen($file, 'c+');
		if ($fp === false) {
			return formAntispamRateLimitHit($bucket, $max, $windowSec);
		}

		flock($fp, LOCK_EX);
		$raw = stream_get_contents($fp);
		$data = json_decode($raw !== false && $raw !== '' ? $raw : '[]', true);
		$hits = [];
		if (is_array($data)) {
			foreach ($data as $ts) {
				$ts = (int)$ts;
				if ($ts > $now - $windowSec) {
					$hits[] = $ts;
				}
			}
		}

		if (count($hits) >= $max) {
			ftruncate($fp, 0);
			rewind($fp);
			fwrite($fp, json_encode($hits));
			fflush($fp);
			flock($fp, LOCK_UN);
			fclose($fp);
			return true;
		}

		$hits[] = $now;
		ftruncate($fp, 0);
		rewind($fp);
		fwrite($fp, json_encode($hits));
		fflush($fp);
		flock($fp, LOCK_UN);
		fclose($fp);
		return false;
	}
}

if (!function_exists('formAntispamValidateCallback')) {
	/**
	 * Проверка заявки на обратный звонок.
	 * Email и капча не требуются: историческая форма передаёт имя и телефон.
	 * @return string|null код причины отказа или null если ок
	 */
	function formAntispamValidateCallback(array $post): ?string
	{
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			return 'method';
		}

		$honeypot = trim((string)($post['company_url'] ?? $post['website'] ?? ''));
		if ($honeypot !== '') {
			return 'honeypot';
		}

		$phone = trim((string)($post['phone'] ?? ''));
		if ($phone === '') {
			return 'empty_phone';
		}
		if (!formAntispamIsValidRuPhone($phone)) {
			return 'invalid_phone';
		}

		return null;
	}
}
