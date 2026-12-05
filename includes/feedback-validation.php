<?php
declare(strict_types=1);

/**
 * Shared server-side validation, bot protection, ownership checks,
 * and rate-limiting helpers for public feedback & complaint review forms.
 */

function feedback_sanitize_multiline(string $value): string
{
    $normalized = str_replace(["\r\n", "\r"], "\n", $value);
    // Strip ASCII control characters & null bytes except newline (\n) and tab (\t); keep Tamil & Unicode intact.
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $normalized);
    return trim($cleaned ?? $normalized);
}

function feedback_sanitize_singleline(string $value): string
{
    $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);
    $collapsed = preg_replace('/\s+/u', ' ', $cleaned ?? $value);
    return trim($collapsed ?? $value);
}

function feedback_is_valid_indian_mobile(string $mobile): bool
{
    if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
        return false;
    }
    if (preg_match('/^(\d)\1{9}$/', $mobile)) {
        return false;
    }
    if (in_array($mobile, ['5556660606', '1234567890', '9876543210'], true)) {
        return false;
    }
    return true;
}

function feedback_has_suspicious_scanner_syntax(string $value): bool
{
    return (bool)preg_match(
        '/(<%|response\.write\s*\(|DBMS_PIPE\.RECEIVE_MESSAGE|WAITFOR\s+DELAY|\bPG_SLEEP\s*\(|\bsleep\s*\(\s*\d+\s*\)|bxss\.me|<script\b|javascript:|onerror\s*=|onload\s*=|\/etc\/passwd|\/etc\/shells|windows[\\\\\/]+win\.ini|BITSADMIN\.exe|boot\.ini|\$\{[^}]*\+\d+|nslookup\s+-q=|base64_decode\s*\(|ctl00\$cphBody\$)/i',
        $value
    );
}

function feedback_has_link_or_phishing_spam(string $value): bool
{
    if (preg_match('/(https?:\/\/|www\.)/i', $value)) {
        if (preg_match('/(\bBTC\b|\bUSDT\b|\bUSDC\b|bitcoin|Coinbase|Binance|Free Spins|Free Gift|Free Cash|iPhone\s*16|carrotquest|telegra\.ph|graph\.org|spellingreport\.com|spellalerts\.com|\?hs=[0-9a-f]{12,})/i', $value)) {
            return true;
        }
    }
    return false;
}

/**
 * Renders hidden anti-bot honeypot field and initializes minimum form dwell timestamp.
 */
function feedback_form_guard_fields(string $context): string
{
    if (empty($_SESSION['feedback_guard'][$context]['rendered_at'])) {
        $_SESSION['feedback_guard'][$context]['rendered_at'] = time();
    }
    return '<div style="position:absolute;left:-9999px;top:-9999px;height:0;width:0;overflow:hidden;" aria-hidden="true">'
        . '<label for="hp_website_' . e($context) . '">Website</label>'
        . '<input type="text" id="hp_website_' . e($context) . '" name="hp_website" value="" tabindex="-1" autocomplete="off">'
        . '</div>'
        . '<input type="hidden" name="feedback_guard_ctx" value="' . e($context) . '">';
}

function feedback_client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 64);
}

/**
 * Sliding-window rate limit backed by temp lock files + recent DB duplicate check.
 * Does not fail open on malformed bursts, returns user-safe error string or null.
 */
function feedback_check_bot_and_rate_limit(PDO $pdo, string $context, string $mobileNo = '', string $messageText = ''): ?string
{
    // 1. Honeypot check
    $honeypot = trim((string)($_POST['hp_website'] ?? ''));
    if ($honeypot !== '') {
        return 'Your submission could not be accepted. Please reload the page and try again.';
    }

    // 2. Form dwell time check (>= 2 seconds between render and submit when session tracks render)
    $renderedAt = (int)($_SESSION['feedback_guard'][$context]['rendered_at'] ?? 0);
    if ($renderedAt > 0 && (time() - $renderedAt) < 2) {
        return 'Please take a moment to review your feedback before submitting.';
    }

    // 3. Sliding-window rate limit per IP (max 5 submissions / 10 min) and per mobile (max 3 / 10 min)
    $now = time();
    $windowSeconds = 600;
    $rateDir = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'sct_feedback_ratelimit';
    if (!is_dir($rateDir)) {
        @mkdir($rateDir, 0750, true);
    }

    $keys = [
        'ip_' . hash('sha256', feedback_client_ip()) => 5,
    ];
    if ($mobileNo !== '') {
        $keys['mob_' . hash('sha256', $mobileNo)] = 3;
    }

    foreach ($keys as $bucketKey => $maxAllowed) {
        $file = $rateDir . DIRECTORY_SEPARATOR . $bucketKey . '.json';
        $fh = @fopen($file, 'c+');
        if ($fh !== false) {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $timestamps = json_decode($raw ?: '[]', true);
            if (!is_array($timestamps)) {
                $timestamps = [];
            }
            $timestamps = array_values(array_filter(
                $timestamps,
                static fn($ts): bool => is_int($ts) && $ts > ($now - $windowSeconds)
            ));
            if (count($timestamps) >= $maxAllowed) {
                flock($fh, LOCK_UN);
                fclose($fh);
                return 'Too many feedback submissions in a short period. Please wait a few minutes and try again.';
            }
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // 4. Prevent rapid accidental duplicate submission of identical text within 5 minutes
    if ($mobileNo !== '' && $messageText !== '') {
        $dupStmt = $pdo->prepare(
            'SELECT id FROM feedback WHERE mobile_no = ? AND feedback_text = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE) LIMIT 1'
        );
        $dupStmt->execute([$mobileNo, $messageText]);
        if ($dupStmt->fetchColumn()) {
            return 'This feedback has already been submitted. Thank you!';
        }
    }

    return null;
}

/**
 * Records a successful submission timestamp into the sliding-window rate limiter
 * and resets form dwell timestamp for next submission.
 */
function feedback_record_submission_rate(string $context, string $mobileNo = ''): void
{
    $now = time();
    $windowSeconds = 600;
    $rateDir = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'sct_feedback_ratelimit';
    if (!is_dir($rateDir)) {
        @mkdir($rateDir, 0750, true);
    }

    $keys = ['ip_' . hash('sha256', feedback_client_ip())];
    if ($mobileNo !== '') {
        $keys[] = 'mob_' . hash('sha256', $mobileNo);
    }

    foreach ($keys as $bucketKey) {
        $file = $rateDir . DIRECTORY_SEPARATOR . $bucketKey . '.json';
        $fh = @fopen($file, 'c+');
        if ($fh !== false) {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $timestamps = json_decode($raw ?: '[]', true);
            if (!is_array($timestamps)) {
                $timestamps = [];
            }
            $timestamps = array_values(array_filter(
                $timestamps,
                static fn($ts): bool => is_int($ts) && $ts > ($now - $windowSeconds)
            ));
            $timestamps[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($timestamps));
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    $_SESSION['feedback_guard'][$context]['rendered_at'] = $now;
}

/**
 * Validates public website feedback submission (`feedback.php`).
 *
 * @return array{errors: string[], data: array{name:string,mobile_no:string,email:?string,rating:?int,feedback_text:string}}
 */
function feedback_validate_public_submission(PDO $pdo, array $post): array
{
    $errors = [];

    $name = feedback_sanitize_singleline((string)($post['name'] ?? ''));
    $mobile = normalize_mobile((string)($post['mobile_no'] ?? ''));
    $email = feedback_sanitize_singleline((string)($post['email'] ?? ''));
    $message = feedback_sanitize_multiline((string)($post['feedback'] ?? ''));
    $rawRating = trim((string)($post['rating'] ?? ''));
    $rating = null;

    if ($name === '' || mb_strlen($name, 'UTF-8') < 2) {
        $errors[] = 'Please enter your name (at least 2 characters).';
    } elseif (mb_strlen($name, 'UTF-8') > 120) {
        $errors[] = 'Name must not exceed 120 characters.';
    } elseif (preg_match('/https?:\/\/|www\./i', $name) || feedback_has_suspicious_scanner_syntax($name)) {
        $errors[] = 'Please enter a valid name without URLs or markup characters.';
    }

    if (!feedback_is_valid_indian_mobile($mobile)) {
        $errors[] = 'Enter a valid 10-digit Indian mobile number.';
    }

    if ($email !== '') {
        if (mb_strlen($email, 'UTF-8') > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        } else {
            $lowerEmail = strtolower($email);
            $domain = substr(strrchr($lowerEmail, '@') ?: '', 1);
            if ($lowerEmail === 'testing@example.com' || in_array($domain, ['example.com', 'example.org', 'example.net', 'email.tst'], true)) {
                $errors[] = 'Please enter your real email address (or leave it blank).';
            }
        }
    }

    if ($rawRating !== '') {
        if (!in_array($rawRating, ['1', '2', '3', '4', '5'], true)) {
            $errors[] = 'Rating must be between 1 and 5.';
        } else {
            $rating = (int)$rawRating;
        }
    }

    $msgLen = mb_strlen($message, 'UTF-8');
    if ($message === '' || $msgLen < 2) {
        $errors[] = 'Please enter your feedback (at least 2 characters).';
    } elseif ($msgLen > 2000) {
        $errors[] = 'Feedback must not exceed 2,000 characters.';
    } elseif (preg_match('/^[\?\.\!\s\-_]+$/u', $message)) {
        $errors[] = 'Please enter meaningful feedback text.';
    } elseif (feedback_has_suspicious_scanner_syntax($message) || feedback_has_link_or_phishing_spam($name . ' ' . $message)) {
        $errors[] = 'Your message contains unsupported characters or promotional links.';
    }

    if (!$errors) {
        $guardError = feedback_check_bot_and_rate_limit($pdo, 'public_feedback', $mobile, $message);
        if ($guardError !== null) {
            $errors[] = $guardError;
        }
    }

    return [
        'errors' => $errors,
        'data' => [
            'name' => $name,
            'mobile_no' => $mobile,
            'email' => $email !== '' ? $email : null,
            'rating' => $rating,
            'feedback_text' => $message,
        ],
    ];
}

/**
 * Validates complaint-specific feedback submission (`complaint-view.php`).
 *
 * @return array{errors: string[], data: array{rating:int,feedback_text:string}}
 */
function feedback_validate_complaint_submission(PDO $pdo, array $complaint, array $post, bool $ownerVerified): array
{
    $errors = [];

    if (!$ownerVerified) {
        $errors[] = 'Please verify your registered mobile number via OTP before submitting complaint feedback.';
    }

    $postedCid = (int)($post['feedback_complaint_id'] ?? 0);
    if ($postedCid <= 0 || $postedCid !== (int)($complaint['id'] ?? 0)) {
        $errors[] = 'Invalid complaint reference for feedback submission.';
    }

    $displayStatus = complaint_display_status($pdo, $complaint);
    if (!in_array($displayStatus, ['Resolved', 'Closed'], true)) {
        $errors[] = 'Feedback can be submitted only after the complaint has been resolved or closed.';
    }

    $existingStmt = $pdo->prepare('SELECT id FROM feedback WHERE complaint_id = ? LIMIT 1');
    $existingStmt->execute([(int)$complaint['id']]);
    if ($existingStmt->fetchColumn()) {
        $errors[] = 'Feedback has already been submitted for this complaint.';
    }

    $rawRating = trim((string)($post['citizen_rating'] ?? ''));
    if (!in_array($rawRating, ['1', '2', '3', '4', '5'], true)) {
        $errors[] = 'Please select a valid star rating between 1 and 5.';
        $rating = 0;
    } else {
        $rating = (int)$rawRating;
    }

    $message = feedback_sanitize_multiline((string)($post['citizen_feedback'] ?? ''));
    $msgLen = mb_strlen($message, 'UTF-8');
    if ($message === '' || $msgLen < 2) {
        $errors[] = 'Please enter your feedback (at least 2 characters).';
    } elseif ($msgLen > 2000) {
        $errors[] = 'Feedback must not exceed 2,000 characters.';
    } elseif (preg_match('/^[\?\.\!\s\-_]+$/u', $message)) {
        $errors[] = 'Please enter meaningful feedback text.';
    } elseif (feedback_has_suspicious_scanner_syntax($message) || feedback_has_link_or_phishing_spam($message)) {
        $errors[] = 'Your feedback contains unsupported characters or promotional links.';
    }

    if (!$errors) {
        $guardError = feedback_check_bot_and_rate_limit(
            $pdo,
            'complaint_feedback_' . (int)$complaint['id'],
            (string)($complaint['mobile_no'] ?? ''),
            $message
        );
        if ($guardError !== null) {
            $errors[] = $guardError;
        }
    }

    return [
        'errors' => $errors,
        'data' => [
            'rating' => $rating,
            'feedback_text' => $message,
        ],
    ];
}
