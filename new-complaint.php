<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/complaint-submission-source.php';
require_once __DIR__ . '/includes/complaint-mobile-otp.php';

$pageTitle = 'New Complaint';
$activePage = 'complaints';
$errors = [];
$successReference = null;
$assignedOfficer = null;
$assignedToIntake = false;
$old = $_POST;

$registrationUser = current_user();
$requiresComplaintOtp = sccomplaint_otp_required($registrationUser);

$requiresComplaintCaptcha = !(
    $registrationUser !== null &&
    can_access_permission(
        $registrationUser,
        'complaints.update'
    )
);

// Only authenticated intake staff may specify a non-website source.
$submissionSources = complaint_submission_sources();
$submissionDetailFields = complaint_submission_detail_fields();
$sourceUser = null;
$canSelectSubmissionSource = false;
if (!empty($_SESSION['user_id'])) {
    try {
        $sourceUser = current_user();
        $canSelectSubmissionSource = $sourceUser !== null
            && in_array($sourceUser['role'] ?? '', ['Super Admin', 'Admin', 'Call Centre'], true);
    } catch (Throwable $exception) {
        log_message('Submission source authorization failed: ' . $exception->getMessage());
    }
}
$submissionSource = 'Website';
$submissionSourceDetail = null;

// All active categories are available directly, without a department selector.
$categoryOptions = [];
$categoryLoadFailed = false;
try {
    $categoryOptions = db()->query(
        'SELECT cc.id, cc.department_id, cc.category_name, cc.sla_days, d.department_name
         FROM complaint_categories cc
         JOIN departments d ON d.id = cc.department_id AND d.is_active = 1
         WHERE cc.is_active = 1 ORDER BY cc.category_name, cc.id'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    $categoryLoadFailed = true;
    $errors[] = 'Complaint categories are unavailable. Please reload the page.';
    log_message('Complaint category preload failed: ' . $error->getMessage());
}

// Fixed citizen-facing order, verified against the 01 Dec 2026 complaint report.
// Require both the original ID and name; if IDs differ on another deployment,
// use an unambiguous name match. Never silently select an unrelated category.
$preferredCategories = [
    [215, 'Garbage'],
    [236, 'Request for Cleaning of Drainage'],
    [11, 'UGD - Cleaning of Drainage'],
    [204, 'Dog - Catching'],
    [21, 'Non illumination of Street Light'],
    [56, 'Water Supply Wastage due to Broken/Damaged Pipeline'],
    [90, 'Removal of Temporary Encroachment'],
    [205, 'Door to Door collection'],
    [115, 'Maintenance/Repairs Of Roads'],
];
$normalizeCategory = static function ($name): string {
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', (string)$name));
};
$mainCategories = [];
$mainCategoryIds = [];
foreach ($preferredCategories as [$expectedId, $expectedName]) {
    $matches = array_values(array_filter($categoryOptions, static function ($item) use ($normalizeCategory, $expectedName) {
        return $normalizeCategory($item['category_name']) === $normalizeCategory($expectedName);
    }));
    $selected = null;
    foreach ($matches as $item) {
        if ((int)$item['id'] === $expectedId) { $selected = $item; break; }
    }
    if ($selected === null && count($matches) === 1) $selected = $matches[0];
    if ($selected !== null) {
        $mainCategories[] = $selected;
        $mainCategoryIds[(int)$selected['id']] = true;
    } else {
        log_message('Preferred complaint category missing or ambiguous: ' . $expectedName);
    }
}
$remainingCategories = array_values(array_filter($categoryOptions, static function ($item) use ($mainCategoryIds) {
    // Hide empty and dash-only placeholder labels from the public dropdown.
    // Keep legitimate names containing hyphens, and leave database records intact.
    $name = (string)$item['category_name'];
    return !isset($mainCategoryIds[(int)$item['id']])
        && preg_match('/[^\s\p{Z}\p{Pd}\x{2212}]/u', $name) === 1;
}));
usort($remainingCategories, static function ($a, $b) {
    return strcasecmp($a['category_name'], $b['category_name']) ?: ((int)$a['id'] <=> (int)$b['id']);
});
$categoryNameCounts = [];
foreach ($categoryOptions as $item) {
    $key = $normalizeCategory($item['category_name']);
    $categoryNameCounts[$key] = ($categoryNameCounts[$key] ?? 0) + 1;
}
$remainingCategoryIds = array_fill_keys(array_map(static fn($item) => (int)$item['id'], $remainingCategories), true);

// Preload all active 60 wards with zone mapping
$wardsList = [];
try {
    $wardsList = db()->query(
        'SELECT w.id AS ward_id, w.ward_no, w.ward_name, z.id AS zone_id, z.zone_no, z.zone_name
         FROM wards w
         JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
         WHERE w.is_active = 1
         ORDER BY w.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    log_message('Wards preload failed: ' . $error->getMessage());
}

// Existing locality master: read-only suggestions, no schema or data changes.
$localities = [];
try {
    $localities = db()->query(
        "SELECT DISTINCT TRIM(l.Locality) AS name, w.id AS ward_id, w.ward_no AS ward_no
         FROM raw_localitymaster l
         JOIN wards w ON w.id = l.WardsMasterID AND w.is_active = 1
         JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
         WHERE l.Locality IS NOT NULL AND TRIM(l.Locality) <> ''
         ORDER BY name, ward_id"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    log_message('Locality suggestions unavailable: ' . $error->getMessage());
}

// Video processing is local to this page. FFmpeg/FFprobe must be installed on the server.
function complaintVideoTool(string $tool): string {
    $configured = getenv(strtoupper($tool) . '_PATH');
    if ($configured && is_file($configured)) return $configured;
    $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
    foreach (['C:/ffmpeg/bin/', 'D:/ffmpeg/bin/', '/usr/bin/', '/usr/local/bin/'] as $dir) {
        if (is_file($dir . $tool . $suffix)) return $dir . $tool . $suffix;
    }
    return $tool . $suffix;
}
function complaintVideoRun(array $command, int $timeout): string {
    if (!function_exists('proc_open')) throw new RuntimeException('Video processing is unavailable on this server. Contact the administrator.');
    $out = tmpfile(); $err = tmpfile();
    if (!$out || !$err) throw new RuntimeException('Unable to prepare video processing.');
    $process = @proc_open($command, [0 => ['pipe','r'], 1 => $out, 2 => $err], $pipes, null, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) { fclose($out); fclose($err); throw new RuntimeException('Video processing is unavailable. Ask the administrator to install FFmpeg and FFprobe.'); }
    fclose($pipes[0]);
    $start = microtime(true); $exit = -1;
    try {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { $exit = $status['exitcode']; break; }
            if (microtime(true) - $start > $timeout) { proc_terminate($process, 9); throw new RuntimeException('Video processing timed out. Try a smaller video.'); }
            usleep(100000);
        } while (true);
        rewind($out); $result = stream_get_contents($out);
        if ($exit !== 0) throw new RuntimeException('Video processing failed. Use a valid MP4, MOV or WebM video, or contact the administrator.');
        return (string)$result;
    } finally { proc_close($process); fclose($out); fclose($err); }
}
function complaintCompressVideo(string $input, int $originalBytes): array {
    $probe = complaintVideoTool('ffprobe'); $encoder = complaintVideoTool('ffmpeg');
    $inspect = static function (string $path) use ($probe): array {
        $data = json_decode(complaintVideoRun([$probe,'-v','error','-protocol_whitelist','file,pipe','-show_entries','format=duration:stream=codec_type,duration','-of','json','-i',$path], 12), true);
        $duration = (float)($data['format']['duration'] ?? 0); $hasVideo = false;
        foreach ($data['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') $hasVideo = true;
            $duration = max($duration, (float)($stream['duration'] ?? 0));
        }
        if (!$hasVideo || !is_finite($duration) || $duration <= 0) throw new RuntimeException('Unable to verify video duration.');
        return [$duration, in_array('audio', array_column($data['streams'] ?? [], 'codec_type'), true)];
    };
    [$duration, $audio] = $inspect($input);
    if ($duration > 40.0) throw new RuntimeException('Video must be 40 seconds or shorter. Please trim it before uploading.');
    $target = min((int)floor($originalBytes / 2), (int)MAX_UPLOAD_BYTES);
    $temp = tempnam(sys_get_temp_dir(), 'scvideo_');
    if ($temp === false) throw new RuntimeException('Unable to prepare compressed video.');
    register_shutdown_function(static function () use ($temp) { if (is_file($temp)) @unlink($temp); });
    // Reserve space for MP4 metadata, then budget video and audio together.
    $totalKbps = (int)floor(max(0, $target - 20000) * 8 / $duration / 1000 * 0.90);
    foreach ([1.0, 0.72, 0.48] as $factor) {
        $budget = (int)floor($totalKbps * $factor);
        $audioKbps = $audio ? min(48, max(16, (int)floor($budget * 0.22))) : 0;
        $videoKbps = $budget - $audioKbps;
        if ($videoKbps < 24) break;
        $width = $videoKbps < 150 ? 320 : ($videoKbps < 400 ? 480 : 720);
        $command = [$encoder,'-nostdin','-hide_banner','-loglevel','error','-y','-protocol_whitelist','file,pipe','-i',$input,
            '-map','0:v:0','-map','0:a:0?','-sn','-dn','-map_metadata','-1','-map_chapters','-1',
            '-vf',"scale=w='min(iw,$width)':h=-2:force_divisible_by=2,fps=24",'-c:v','libx264','-preset','veryfast','-threads','2','-pix_fmt','yuv420p',
            '-b:v',$videoKbps.'k','-maxrate',$videoKbps.'k','-bufsize',($videoKbps*2).'k'];
        if ($audio) array_push($command,'-c:a','aac','-ac','1','-b:a',$audioKbps.'k'); else $command[] = '-an';
        array_push($command,'-movflags','+faststart','-f','mp4',$temp);
        complaintVideoRun($command, 60);
        clearstatcache(true, $temp); $size = filesize($temp);
        if ($size !== false && $size > 0 && $size <= $target) {
            [$outputDuration] = $inspect($temp);
            if (abs($outputDuration - $duration) <= 0.25 && $outputDuration <= 40.25) return ['path'=>$temp,'size'=>$size];
        }
    }
    throw new RuntimeException('Could not reduce this video to half its original size without excessive quality loss. Try a different or shorter video.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    try {
        $sourceInput=complaint_submission_input($_POST,$canSelectSubmissionSource);
        $submissionSource=$sourceInput['source'];
        $submissionSourceDetail=$sourceInput['detail'];
    } catch (InvalidArgumentException $exception) {
        $errors[]=$exception->getMessage();
    }

    $name = trim($_POST['name'] ?? '');
    $mobile = normalize_mobile($_POST['mobile_no'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $locationName = trim($_POST['location_name'] ?? ($_POST['street_name'] ?? ''));
    $wardId = (int)($_POST['ward_id'] ?? 0);
    $zoneId = (int)($_POST['zone_id'] ?? 0);
    $doorNo = trim($_POST['door_no'] ?? '');
    $assessmentNo = trim($_POST['assessment_no'] ?? '');
    $latitude = trim($_POST['latitude'] ?? '');
    $longitude = trim($_POST['longitude'] ?? '');
    $departmentId = 0; // Derived from the selected category inside the transaction.
    $categoryChoice = $_POST['complaint_category_id'] ?? '';
    if ($categoryChoice === 'other') $categoryChoice = 'others';
    $requestedCategory = $categoryChoice === 'others' ? ($_POST['other_category_id'] ?? '') : $categoryChoice;
    $categoryId = is_string($requestedCategory) && preg_match('/^[1-9][0-9]*$/D', $requestedCategory)
        ? (int)$requestedCategory : 0;
    $allowedCategoryIds = $categoryChoice === 'others' ? $remainingCategoryIds : $mainCategoryIds;
    if (!isset($allowedCategoryIds[$categoryId])) $categoryId = 0;
    $description = trim($_POST['description'] ?? ($_POST['description_english'] ?? ''));
    $captchaAnswer = trim($_POST['captcha_answer'] ?? '');

    // 1. Personal validations
    if ($name === '') $errors[] = 'Name is required.';
    if (!preg_match('/^[6-9]\d{9}$/', $mobile)) $errors[] = 'Enter a valid 10-digit mobile number.';
    if ($requiresComplaintOtp && !sccomplaint_otp_remaining(db(), $mobile)) $errors[] = 'Verify your mobile number with SMS OTP before submitting the complaint.';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';

    // 2. Location validations (Direct GPS / Locality)
    if ($locationName === '') {
        $errors[] = 'Location / Area Name is required.';
    }

    if ($wardId <= 0 || $zoneId <= 0) {
        $errors[] = 'Ward and Zone are required. Capture your GPS location or choose Ward from the dropdown.';
    } else {
        $wardCheck = db()->prepare(
            'SELECT w.id, w.ward_no, z.id AS zone_id, z.zone_no
             FROM wards w
             JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
             WHERE w.id = ? AND w.is_active = 1 LIMIT 1'
        );
        $wardCheck->execute([$wardId]);
        $wardRow = $wardCheck->fetch(PDO::FETCH_ASSOC);

        if (!$wardRow) {
            $errors[] = 'The selected Ward is invalid or inactive.';
        } else {
            $zoneId = (int)$wardRow['zone_id'];
        }
    }

    if ($categoryId <= 0) $errors[] = 'Select a complaint category.';
    if ($description === '') $errors[] = 'Complaint description is required.';
    if ($requiresComplaintCaptcha) {
        $expectedCaptcha = $_SESSION['complaint_captcha'] ?? '';

        if (!is_string($expectedCaptcha)
            || $expectedCaptcha === ''
            || $captchaAnswer === ''
            || !hash_equals($expectedCaptcha, strtolower($captchaAnswer))) {
            $errors[] = 'Captcha answer is incorrect.';
        }
    }

    // 3. Multi-file upload processing
    $files = $_FILES['attachments'] ?? null;
    $validFiles = [];
    $videoUploadLimit = 20 * 1024 * 1024;

    $allowedMimeMap = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    if ($files && is_array($files['name'] ?? null)) {
        foreach ($files['name'] as $index => $fileName) {
            if ($fileName === '') continue;

            if (count($validFiles) >= MAX_ATTACHMENTS) {
                $errors[] = 'A maximum of ' . MAX_ATTACHMENTS . ' attachments is allowed.';
                break;
            }

            $errorCode = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
            $size = (int)($files['size'][$index] ?? 0);
            $tmpName = $files['tmp_name'][$index] ?? '';

            if ($errorCode !== UPLOAD_ERR_OK) {
                $errors[] = "Attachment '{$fileName}' could not be uploaded (error code: {$errorCode}).";
                continue;
            }

            $ext = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
            $isVideo = in_array($ext, ['mp4', 'mov', 'webm'], true);
            if ($size > ($isVideo ? $videoUploadLimit : MAX_UPLOAD_BYTES)) {
                $errors[] = "Attachment '{$fileName}' exceeds the " . round(($isVideo ? $videoUploadLimit : MAX_UPLOAD_BYTES) / (1024 * 1024)) . " MB size limit.";
                continue;
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($tmpName) ?: '';
            $ext = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));

            if ($isVideo) {
                if (!in_array($mime, ['video/mp4','video/quicktime','video/webm','video/x-m4v','application/mp4'], true) || !is_uploaded_file($tmpName)) {
                    $errors[] = "Attachment '{$fileName}' is not a supported video.";
                    continue;
                }
                // Defer encoding until all form and file validation has passed.
                $validFiles[] = ['tmp_name'=>$tmpName,'original_name'=>$fileName,'mime_type'=>'video/mp4','extension'=>'mp4','size'=>$size,'video'=>true];
                continue;
            }

            $normalizedExt = null;
            if (isset($allowedMimeMap[$mime])) {
                $normalizedExt = $allowedMimeMap[$mime];
            } elseif (in_array($ext, ['docx', 'xlsx', 'doc', 'xls', 'pdf', 'png', 'jpg', 'jpeg'], true)) {
                $validMimes = ['application/zip', 'application/octet-stream', 'application/x-zip-compressed', 'text/plain'];
                if (in_array($mime, $validMimes, true) || isset($allowedMimeMap[$mime])) {
                    $normalizedExt = in_array($ext, ['jpg', 'jpeg'], true) ? 'jpg' : $ext;
                }
            }

            if ($normalizedExt === null) {
                $errors[] = "Attachment '{$fileName}' has an unsupported file format. Allowed: PDF, DOC, DOCX, XLS, XLSX, PNG, JPG, MP4, MOV, WEBM.";
                continue;
            }

            $validFiles[] = [
                'tmp_name' => $tmpName,
                'original_name' => $fileName,
                'mime_type' => $mime,
                'extension' => $normalizedExt,
                'size' => $size,
            ];
        }
    }

    if (!$errors) {
        foreach ($validFiles as &$file) {
            if (empty($file['video'])) continue;
            try {
                $compressed = complaintCompressVideo($file['tmp_name'], $file['size']);
                $file['tmp_name'] = $compressed['path'];
                $file['size'] = $compressed['size'];
                $file['original_name'] = pathinfo($file['original_name'], PATHINFO_FILENAME) . '.mp4';
                $file['compressed'] = true;
            } catch (Throwable $exception) {
                $errors[] = $file['original_name'] . ': ' . $exception->getMessage();
                break;
            }
        }
        unset($file);
    }
    if (!$errors) {
        $pdo = db();

        try {
            $pdo->beginTransaction();
            if ($requiresComplaintOtp) sccomplaint_otp_consume($pdo, $mobile);

            $categoryStmt = $pdo->prepare(
                'SELECT cc.id, cc.department_id, cc.sla_days FROM complaint_categories cc
                 JOIN departments d ON d.id = cc.department_id AND d.is_active = 1
                 WHERE cc.id = ? AND cc.is_active = 1 LIMIT 1'
            );
            $categoryStmt->execute([$categoryId]);
            $category = $categoryStmt->fetch();

            if (!$category) {
                throw new RuntimeException('The selected complaint category is invalid.');
            }

            $departmentId = (int)$category['department_id'];
            $dueDate = date('Y-m-d H:i:s', strtotime('+' . (int)$category['sla_days'] . ' days'));
            $derivedLocationAddress = trim(($doorNo !== '' ? $doorNo . ', ' : '') . $locationName);

            // Check if description has Tamil script
            $hasTamil = (bool)preg_match('/[\x{0B80}-\x{0BFF}]/u', $description);
            $descEnglish = $description;
            $descTamil = $hasTamil ? $description : null;

            $insert = $pdo->prepare(
                'INSERT INTO complaints
                 (reference_no, citizen_name, mobile_no, email, communication_address, street_id, ward_id, zone_id,
                  door_no, location_address, landmark, latitude, longitude, assessment_no, department_id, category_id, description_tamil,
                  description_english, status, source, due_at, created_at, updated_at)
                 VALUES (NULL, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $insert->execute([
                $name,
                $mobile,
                $email !== '' ? $email : null,
                $derivedLocationAddress,
                $wardId,
                $zoneId,
                $doorNo,
                $derivedLocationAddress,
                $locationName,
                $latitude !== '' ? $latitude : null,
                $longitude !== '' ? $longitude : null,
                $assessmentNo !== '' ? $assessmentNo : null,
                $departmentId,
                $categoryId,
                $descTamil,
                $descEnglish,
                'Registered',
                $submissionSource,
                $dueDate,
            ]);

            $complaintId = (int)$pdo->lastInsertId();
            // Keep public and detail-free registrations backward-compatible while
            // requiring the additive migration for any supplied staff metadata.
            if ($submissionSourceDetail !== null) {
                if (!complaint_submission_detail_column_ready($pdo)) {
                    throw new RuntimeException('Submission source detail storage is not installed. Apply the submission source migration before saving this detail.');
                }
                $pdo->prepare('UPDATE complaints SET submission_source_detail=? WHERE id=?')
                    ->execute([$submissionSourceDetail,$complaintId]);
            }

            // Detect legacy BEFORE INSERT triggers
            $insertCheck = $pdo->prepare(
                'SELECT assigned_officer_id, status FROM complaints WHERE id = ? LIMIT 1'
            );
            $insertCheck->execute([$complaintId]);
            $insertedState = $insertCheck->fetch(PDO::FETCH_ASSOC);
            if (!$insertedState || $insertedState['assigned_officer_id'] !== null
                || $insertedState['status'] !== 'Registered') {
                throw new RuntimeException(
                    'Unsafe database-side auto-assignment detected. Ask an administrator to review the complaint insertion trigger.'
                );
            }

            $reference = allocate_tcgrp_reference($pdo, $zoneId, $wardId);

            $pdo->prepare('UPDATE complaints SET reference_no = ? WHERE id = ?')
                ->execute([$reference, $complaintId]);

            $pdo->prepare(
                'INSERT INTO complaint_status_history
                 (complaint_id, old_status, new_status, remarks, changed_by)
                 VALUES (?, NULL, ?, ?, NULL)'
            )->execute([$complaintId, 'Registered', 'Complaint registered through the public website.']);

            // Save attachments
            $uploadDirectory = __DIR__ . '/storage/uploads/complaints/' . $complaintId . '/';
            if ($validFiles && !is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) {
                throw new RuntimeException('Unable to create the attachment directory.');
            }

            foreach ($validFiles as $file) {
                $storedName = bin2hex(random_bytes(16)) . '.' . $file['extension'];
                $target = $uploadDirectory . $storedName;

                $moved = (!empty($file['compressed']) || (PHP_SAPI === 'cli' && file_exists($file['tmp_name'])))
                    ? copy($file['tmp_name'], $target)
                    : move_uploaded_file($file['tmp_name'], $target);

                if (!$moved) {
                    throw new RuntimeException('Unable to store an attachment.');
                }

                $relativePath = 'storage/uploads/complaints/' . $complaintId . '/' . $storedName;
                $pdo->prepare(
                    'INSERT INTO complaint_attachments
                     (complaint_id, file_path, original_name, mime_type, file_size)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    $complaintId,
                    $relativePath,
                    $file['original_name'],
                    $file['mime_type'],
                    $file['size'],
                ]);
            }

            // Automatic allocation following PDF policy
            $initialOfficer = assign_officer_for_complaint($complaintId, $departmentId, $categoryId, $wardId, $zoneId);
            if ($initialOfficer === null) {
                $initialOfficer = assign_complaint_to_intake($complaintId, $departmentId, $categoryId, $wardId, $zoneId);
                $assignedToIntake = ($initialOfficer !== null);
            }

            if ($initialOfficer === null) {
                throw new RuntimeException(
                    'No eligible departmental or central intake officer is configured. Please contact the complaint administrator.'
                );
            }

            $assignedOfficer = get_assigned_officer_for_complaint($complaintId);

            // Keep the complaint and its original staff attribution atomic.
            $actor = $canSelectSubmissionSource ? $sourceUser : null;
            $registrationChannel = $actor !== null ? 'Staff'
                : ($sourceUser !== null ? 'Other authenticated' : (!empty($_SESSION['user_id']) ? 'Unknown' : 'Citizen'));
            $pdo->prepare(
                'INSERT INTO complaint_registration_activity
                    (complaint_id, registered_by_user_id, registered_by_name, registered_by_role,
                     registration_channel, submission_source, registered_at)
                 SELECT id, ?, ?, ?, ?, ?, created_at FROM complaints WHERE id = ?'
            )->execute([
                $actor !== null ? (int)$actor['id'] : null,
                $actor['full_name'] ?? null,
                $actor['role'] ?? null,
                $registrationChannel,
                $submissionSource,
                $complaintId,
            ]);

            require_once __DIR__ . '/includes/complaint-sms.php';
            scsms_capture($pdo,$complaintId,'registration',1,(int)$initialOfficer);
            $pdo->commit();

            sccomplaint_otp_clear();
            $_SESSION['complaint_captcha'] = strtolower(bin2hex(random_bytes(2)));
            $successReference = $reference;
            $old = [];
            $submissionSource = 'Website';
            $submissionSourceDetail = null;
            audit_log(null, 'public_complaint_created', 'complaint', $complaintId, ['reference_no' => $reference]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            log_message('Complaint submission failed: ' . $exception->getMessage());
            $localDebug = APP_ENV === 'local'
                && strtolower(str_replace('\\', '/', (string)realpath(__DIR__))) === 'd:/xampp/htdocs/test/smartcitytiruppur'
                && strtoupper((string)gethostname()) !== 'ICCCSERVER1'
                && (PHP_SAPI === 'cli' || (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
                    && empty($_SERVER['HTTP_X_FORWARDED_FOR']) && empty($_SERVER['HTTP_FORWARDED'])));
            $errors[] = $localDebug ? $exception->getMessage()
                : 'The complaint could not be saved. Please try again.';
        }
    }
}

if (empty($_SESSION['complaint_captcha'])) {
    $_SESSION['complaint_captcha'] = strtolower(bin2hex(random_bytes(2)));
}

$otpFormMobile = normalize_mobile((string)($old['mobile_no'] ?? ''));
$otpFormRemaining = $requiresComplaintOtp ? sccomplaint_otp_remaining(db(), $otpFormMobile) : 0;
include __DIR__ . '/includes/header.php';
?>

<section class="page-banner bg-primary text-white py-4" style="background: linear-gradient(135deg, #0d3c61 0%, #15578a 100%);">
    <div class="container-xxl">
        <h1 class="h2 fw-bold mb-1"><i class="bi bi-pencil-square me-2"></i><?= e(t('New Complaint Registration')) ?></h1>
        <p class="mb-0 text-white-50"><?= e(t('Register your grievance with automatic GPS Ward/Zone capture, voice-enabled description, and automated officer allocation.')) ?></p>
    </div>
</section>

<div class="container-xxl py-5">
    <?php if ($successReference): ?>
        <div class="alert alert-success border-0 shadow-sm p-4 mb-4">
            <div class="d-flex align-items-center gap-3 mb-3">
                <div class="bg-success text-white p-3 rounded-circle"><i class="bi bi-check-lg fs-2"></i></div>
                <div>
                    <h2 class="h4 fw-bold mb-1 text-success"><?= e(t('Complaint Registered Successfully')) ?></h2>
                    <p class="mb-0 text-muted"><?= e(t('Your grievance has been recorded in the Smart City Tiruppur Grievance Management System.')) ?></p>
                </div>
            </div>
            <div class="p-3 bg-white border rounded text-dark mb-3">
                <div class="small text-muted fw-bold"><?= e(t('COMPLAINT REFERENCE NUMBER')) ?></div>
                <div class="display-6 fw-bold text-primary"><?php echo e($successReference); ?></div>
            </div>

            <?php if ($assignedOfficer): ?>
                <div class="p-3 bg-white border rounded text-dark mb-3">
                    <div class="fw-bold text-success mb-1">
                        <i class="bi bi-person-check-fill me-1"></i>
                        <?php echo $assignedToIntake ? 'Complaint Intake Officer (specialist routing pending):' : 'Automatically Allocated Field Officer:'; ?>
                    </div>
                    <div class="fs-5 fw-semibold text-dark">
                        <?php echo e($assignedOfficer['officer_name']); ?>
                        <?php if (!empty($assignedOfficer['designation'])): ?>
                            <span class="badge bg-light text-dark border ms-1"><?php echo e($assignedOfficer['designation']); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($assignedOfficer['mobile_no'])): ?>
                        <div class="small text-muted mt-1"><i class="bi bi-telephone me-1"></i><?= e(t('Official Contact:')) ?> <strong><?php echo e($assignedOfficer['mobile_no']); ?></strong></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="alert alert-info py-2 px-3 small">
                    <i class="bi bi-info-circle me-1"></i><?= e(t('Your complaint has been registered and is awaiting officer assignment.')) ?>
                </div>
            <?php endif; ?>

            <a class="btn btn-success fw-bold px-4" href="<?php echo e(url('complaint-status.php?reference_no=' . urlencode($successReference))); ?>">
                <i class="bi bi-search me-1"></i> <?= e(t('Track Complaint Status')) ?>
            </a>
            <a class="btn btn-outline-secondary px-4 ms-2" href="<?php echo e(url('new-complaint.php')); ?>">
                <i class="bi bi-plus-circle me-1"></i> <?= e(t('Register Another Complaint')) ?>
            </a>
        </div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-danger border-0 shadow-sm p-3 mb-4">
            <div class="fw-bold mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i><?= e(t('Please correct the following:')) ?></div>
            <ul class="mb-0 ps-3">
                <?php foreach ($errors as $error): ?>
                    <li><?php echo e(t($error)); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" class="complaint-form-shell" id="newComplaintForm">
        <?php echo csrf_field(); ?>

        <!-- Hidden GPS coordinates -->
        <input type="hidden" id="latitude" name="latitude" value="<?php echo e($old['latitude'] ?? ''); ?>">
        <input type="hidden" id="longitude" name="longitude" value="<?php echo e($old['longitude'] ?? ''); ?>">

        <!-- 1. Personal Information Panel -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-bottom">
                <h2 class="h5 fw-bold mb-0 text-primary"><i class="bi bi-person-fill me-2"></i><?= e(t('1. Personal Information')) ?></h2>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold required"><?= e(t('Citizen Full Name')) ?></label>
                        <input class="form-control" name="name" value="<?php echo e($old['name'] ?? ''); ?>" placeholder="<?= e(t('Enter your full name')) ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold required"><?= e(t('Mobile Number')) ?></label>
                        <div class="input-group">
                            <span class="input-group-text bg-light"><i class="bi bi-phone"></i></span>
                            <input class="form-control" id="mobile_no" name="mobile_no" maxlength="10" inputmode="numeric"
                                   placeholder="10-digit mobile number" value="<?php echo e($old['mobile_no'] ?? ''); ?>" required>
                            <?php if ($requiresComplaintOtp): ?>
                            <button class="btn btn-outline-primary" type="button" id="complaintSendOtp">
                                <?= e(t('Send OTP')) ?>
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php if ($requiresComplaintOtp): ?>
                        <div id="complaintOtpState" role="status" aria-live="polite" class="small mt-1 <?= $otpFormRemaining ? 'text-success' : 'text-muted' ?>"><?= e(t($otpFormRemaining ? 'Mobile number verified successfully.' : 'Mobile OTP verification is required before submission.')) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($requiresComplaintOtp): ?>
                    <div class="col-md-4">
                        <label for="complaint_otp" class="form-label fw-semibold required"><?= e(t('Enter OTP')) ?></label>
                        <div class="input-group">
                            <input class="form-control<?= $otpFormRemaining ? ' is-valid' : '' ?>" id="complaint_otp" maxlength="6" inputmode="numeric" autocomplete="one-time-code" placeholder="<?= e(t($otpFormRemaining ? 'Verified' : '6-digit OTP')) ?>" aria-describedby="complaintOtpState" <?= $otpFormRemaining ? 'readonly' : 'disabled' ?>>
                        </div>
                        <input type="hidden" id="otp_verified" value="<?= $otpFormRemaining ? '1' : '0' ?>">
                    </div>
                    <?php endif; ?>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold"><?= e(t('Email Address')) ?> <span class="text-muted fw-normal"><?= e(t('(Optional)')) ?></span></label>
                        <div class="input-group">
                            <span class="input-group-text bg-light"><i class="bi bi-envelope"></i></span>
                            <input class="form-control" type="email" name="email" value="<?php echo e($old['email'] ?? ''); ?>" placeholder="name@example.com">
                        </div>
                    </div>
                    <?php if ($canSelectSubmissionSource): ?>
                    <div class="col-md-6">
                        <label for="submission_source" class="form-label fw-semibold">Submission Source <span class="text-muted fw-normal">(Optional)</span></label>
                        <select class="form-select" id="submission_source" name="submission_source">
                            <option value="">Select submission source (optional)</option>
                            <?php foreach ($submissionSources as $sourceOption): ?>
                                <option value="<?php echo e($sourceOption); ?>" <?php echo $submissionSource === $sourceOption ? 'selected' : ''; ?>><?php echo e($sourceOption); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="small text-muted mt-1">Defaults to Website if no other source is selected.</div>
                    </div>
                    <?php $field=$submissionDetailFields[$submissionSource]??null; ?>
                    <div class="col-md-6" id="submission-source-detail-panel" <?= $field?'':'hidden' ?>>
                        <label for="submission_source_detail" class="form-label fw-semibold"><span id="submission-source-detail-label"><?=e($field['label']??'Submission source detail')?></span> <span class="text-muted fw-normal">(Optional)</span></label>
                        <input class="form-control" type="text" id="submission_source_detail" name="submission_source_detail"
                            maxlength="255" autocomplete="off" value="<?=e($submissionSourceDetail??'')?>"
                            placeholder="<?=e($field['placeholder']??'')?>" <?= $field?'':'disabled' ?>>
                        <div class="form-text">Enter the account or number used to submit the complaint, if known.</div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- 2. Location & GPS Ward Verification Panel -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h5 fw-bold mb-0 text-primary"><i class="bi bi-geo-alt-fill me-2"></i><?= e(t('2. Location & Ward Verification')) ?></h2>
                <button type="button" class="btn btn-sm btn-outline-primary shadow-sm" id="use-complaint-location">
                    <i class="bi bi-crosshair me-1"></i> <?= e(t('Capture Location')) ?>
                </button>
            </div>
            <div class="card-body p-4">
                <!-- GPS Status / Matched Ward Banner -->
                <div id="complaint-location-status" style="display: none;"></div>

                <div class="row g-3">
                    <!-- Location / Area Name (Simple Text - No Table Dropdown) -->
                    <div class="col-lg-6">
                        <label class="form-label fw-semibold required"><?= e(t('Location / Area / Landmark')) ?></label>
                        <div class="position-relative">
                        <div class="input-group">
                            <span class="input-group-text bg-light"><i class="bi bi-pin-map"></i></span>
                            <input class="form-control form-control-lg" id="location_name" name="location_name" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="complaint-localities"
                                   placeholder="<?= e(t('Enter area, colony, street or landmark...')) ?>"
                                   value="<?php echo e($old['location_name'] ?? ($old['street_name'] ?? '')); ?>" required>
                        </div>
                        <div id="complaint-localities"
     role="listbox"
     aria-label="<?= e(t('Matching localities')) ?>"
     class="dropdown-menu shadow-sm w-100 p-1"
     style="position:absolute;top:100%;left:0;max-height:260px;overflow-y:auto;z-index:1050;">
</div>
</div>
                        <div class="form-text small" id="locality-help"><?= e(t('Choose a locality suggestion or type your area / landmark manually.')) ?></div>
                    </div>

                    <!-- Ward (Direct Selector: auto-filled on GPS, manually editable anytime) -->
                    <div class="col-md-3">
                        <label class="form-label fw-semibold required" for="ward_id"><?= e(t('Ward')) ?></label>
                        <select class="form-select form-select-lg" id="ward_id" name="ward_id" required>
                            <option value=""><?= e(t('Select Ward')) ?></option>
                            <?php
                                $zonesGroup = [];
                                foreach ($wardsList as $w) {
                                    $zonesGroup[(int)$w['zone_id']][] = $w;
                                }
                                foreach ($zonesGroup as $zId => $wArr):
                            ?>
                                <optgroup label="<?php echo e($wArr[0]['zone_no'] ?? ('Zone ' . $zId)); ?>" data-zone-id="<?php echo (int)$zId; ?>">
                                    <?php foreach ($wArr as $w): ?>
                                        <option value="<?php echo (int)$w['ward_id']; ?>"
                                                data-zone-id="<?php echo (int)$w['zone_id']; ?>"
                                                data-zone-no="<?php echo e($w['zone_no']); ?>"
                                                data-ward-no="<?php echo e($w['ward_no']); ?>"
                                                <?php echo ((int)($old['ward_id'] ?? 0) === (int)$w['ward_id']) ? 'selected' : ''; ?>>
                                            <?php echo e($w['ward_no'] . ($w['ward_name'] ? ' (' . $w['ward_name'] . ')' : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Zone (Direct Selector: auto-filled on GPS or ward selection, manually editable anytime) -->
                    <div class="col-md-3">
                        <label class="form-label fw-semibold required" for="zone_id"><?= e(t('Zone')) ?></label>
                        <select class="form-select form-select-lg" id="zone_id" name="zone_id" required>
                            <option value=""><?= e(t('Select Zone')) ?></option>
                            <?php
                                $uniqueZones = [];
                                foreach ($wardsList as $w) {
                                    $zid = (int)$w['zone_id'];
                                    if (!isset($uniqueZones[$zid])) {
                                        $uniqueZones[$zid] = [
                                            'zone_id' => $zid,
                                            'zone_no' => $w['zone_no'],
                                            'zone_name' => $w['zone_name'],
                                        ];
                                    }
                                }
                                foreach ($uniqueZones as $z):
                            ?>
                                <option value="<?php echo (int)$z['zone_id']; ?>"
                                        <?php echo ((int)($old['zone_id'] ?? 0) === (int)$z['zone_id']) ? 'selected' : ''; ?>>
                                    <?php echo e($z['zone_no'] . ($z['zone_name'] ? ' (' . $z['zone_name'] . ')' : '')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Door No / Building -->
                    <div class="col-md-6">
                        <label class="form-label fw-semibold"><?= e(t('Door No / Flat / Building / Plot No')) ?> <span class="text-muted fw-normal"><?= e(t('(Optional)')) ?></span></label>
                        <input class="form-control" id="door_no" name="door_no" value="<?php echo e($old['door_no'] ?? ''); ?>" placeholder="<?= e(t('e.g. Door No. 14-B, 2nd Floor')) ?>">
                    </div>


                </div>
            </div>
        </section>

        <!-- 3. Complaint Details Panel -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-bottom">
                <h2 class="h5 fw-bold mb-0 text-primary"><i class="bi bi-chat-left-text-fill me-2"></i><?= e(t('3. Complaint Details')) ?></h2>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <?php
                        $oldChoice = (string)($old['complaint_category_id'] ?? '');
                        if ($oldChoice === 'other') $oldChoice = 'others';
                        $oldOther = (int)($old['other_category_id'] ?? 0);
                        // Preserve an existing category after form validation.
                        $oldActual = $oldChoice === 'others' ? $oldOther : (int)$oldChoice;
                        $showOthers = $oldChoice === 'others' || ($oldActual > 0 && !isset($mainCategoryIds[$oldActual]));
                        ?>
                        <label class="form-label fw-semibold required" for="complaint_category_id"> <?= e(t('Complaint Category')) ?></label>
                        <select class="form-select form-select-lg" id="complaint_category_id" name="complaint_category_id" required>
                            <option value=""><?= e(t('Select complaint category')) ?></option>
                            <?php foreach ($mainCategories as $item):
                                $label = $item['category_name'];
                            ?>
                                <option value="<?php echo (int)$item['id']; ?>" <?php echo (!$showOthers && $oldActual === (int)$item['id']) ? 'selected' : ''; ?>><?php echo e(t((string)$label)); ?></option>
                            <?php endforeach; ?>
                            <option value="others" <?php echo $showOthers ? 'selected' : ''; ?>>Others</option>
                        </select>
                        <div class="form-text small" id="complaint-category-help"><?php echo e(t($categoryLoadFailed ? 'Category data unavailable; please reload the page.' : 'Choose a common complaint category or select Others.')); ?></div>
                        <div id="other-category-wrap" class="mt-3" <?php echo $showOthers ? '' : 'hidden'; ?>>
                            <label class="form-label fw-semibold required" for="other_category_id"><?= e(t('Select Other Complaint Category')) ?></label>
                            <select class="form-select form-select-lg" id="other_category_id" name="other_category_id" <?php echo $showOthers ? 'required' : 'disabled'; ?>>
                                <option value=""><?= e(t('Select complaint category')) ?></option>
                                <?php foreach ($remainingCategories as $item):
                                    $label = $item['category_name'];
                                ?>
                                    <option value="<?php echo (int)$item['id']; ?>" <?php echo ($showOthers && $oldActual === (int)$item['id']) ? 'selected' : ''; ?>><?php echo e(t((string)$label) . (($categoryNameCounts[$normalizeCategory($label)] ?? 0) > 1 ? ' — ' . t((string)$item['department_name']) . ' (#' . (int)$item['id'] . ')' : '')); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div id="other-category-picker" class="position-relative" hidden>
                                <button type="button" id="other-category-toggle" class="form-select form-select-lg text-start text-wrap" aria-expanded="false" aria-controls="other-category-menu"><?= e(t('Select complaint category')) ?></button>
                                <div id="other-category-menu" class="position-absolute start-0 end-0 bg-white border rounded shadow p-2 mt-1" style="z-index:1050" hidden>
                                    <div class="input-group mb-2">
                                        <span class="input-group-text bg-light"><i class="bi bi-search" aria-hidden="true"></i></span>
                                        <input type="search" class="form-control" id="other_category_search" aria-label="<?= e(t('Search other complaint categories')) ?>" placeholder="<?= e(t('Search categories...')) ?>" autocomplete="off">
                                    </div>
                                    <div id="other-category-results" style="max-height:240px;overflow-y:auto" role="group" aria-label="<?= e(t('Matching complaint categories')) ?>"></div>
                                    <div id="other-category-count" class="small text-muted px-2 pt-1" aria-live="polite"></div>
                                </div>
                            </div>
                        </div>
                        <script>
                        (() => {
                            const main = document.getElementById('complaint_category_id');
                            const other = document.getElementById('other_category_id');
                            const wrap = document.getElementById('other-category-wrap');
                            const picker = document.getElementById('other-category-picker');
                            const toggle = document.getElementById('other-category-toggle');
                            const menu = document.getElementById('other-category-menu');
                            const search = document.getElementById('other_category_search');
                            const results = document.getElementById('other-category-results');
                            const count = document.getElementById('other-category-count');
                            const options = Array.from(other.options).slice(1);
                            const initialValue = other.value;
                            other.hidden = true;
                            other.style.display = 'none';
                            other.tabIndex = -1;
                            picker.hidden = false;
                            document.querySelector('label[for="other_category_id"]').htmlFor = toggle.id;
                            function updateLabel() {
                                toggle.textContent = other.value ? other.selectedOptions[0].textContent : 'Select complaint category';
                                toggle.classList.toggle('is-invalid', false);
                            }
                            function close(focus = false) {
                                menu.hidden = true;
                                toggle.setAttribute('aria-expanded', 'false');
                                if (focus) toggle.focus();
                            }
                            function render() {
                                const query = search.value.trim().toLowerCase();
                                const matches = options.filter(o => o.textContent.toLowerCase().includes(query));
                                results.replaceChildren();
                                matches.forEach(o => {
                                    const button = document.createElement('button');
                                    button.type = 'button';
                                    button.className = 'btn btn-light w-100 text-start text-wrap mb-1' + (other.value === o.value ? ' active' : '');
                                    button.textContent = o.textContent;
                                    button.addEventListener('click', () => {
                                        other.value = o.value;
                                        other.dispatchEvent(new Event('change', {bubbles:true}));
                                        updateLabel();
                                        close(true);
                                    });
                                    results.append(button);
                                });
                                count.textContent = matches.length ? matches.length + ' categories found' : 'No matching categories';
                            }
                            function open() {
                                if (other.disabled) return;
                                search.value = '';
                                render();
                                menu.hidden = false;
                                toggle.setAttribute('aria-expanded', 'true');
                                search.focus();
                            }
                            function sync() {
                                const visible = main.value === 'others';
                                wrap.hidden = !visible;
                                other.disabled = !visible;
                                other.required = visible;
                                toggle.disabled = !visible;
                                close();
                                updateLabel();
                            }
                            toggle.addEventListener('click', () => menu.hidden ? open() : close());
                            search.addEventListener('input', render);
                            picker.addEventListener('keydown', event => {
                                if (event.key === 'Escape') { event.preventDefault(); close(true); }
                                if (menu.hidden) return;
                                const buttons = Array.from(results.querySelectorAll('button'));
                                const index = buttons.indexOf(document.activeElement);
                                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                                    event.preventDefault();
                                    const next = event.key === 'ArrowDown' ? index + 1 : index - 1;
                                    if (next < 0) search.focus(); else buttons[Math.min(next, buttons.length-1)]?.focus();
                                }
                                if (event.key === 'Enter' && event.target === search) {
                                    event.preventDefault();
                                    if (buttons.length === 1) buttons[0].click();
                                    else buttons[0]?.focus();
                                }
                            });
                            document.addEventListener('click', event => { if (!picker.contains(event.target)) close(); });
                            picker.addEventListener('focusout', event => { if (event.relatedTarget && !picker.contains(event.relatedTarget)) close(); });
                            other.addEventListener('invalid', event => {
                                event.preventDefault();
                                toggle.classList.add('is-invalid');
                                open();
                            });
                            main.addEventListener('change', sync);
                            main.form.addEventListener('reset', () => setTimeout(() => {
                                other.value = initialValue;
                                sync();
                            }, 0));
                            sync();
                        })();
                        </script>
                    </div>

                    <!-- Single Complaint Description with Voice Input Button -->
                    <div class="col-12">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label fw-semibold required mb-0"><?= e(t('Complaint Description')) ?></label>
                            <button type="button" class="btn btn-outline-primary btn-sm fw-semibold shadow-sm" data-bs-toggle="modal" data-bs-target="#voiceInputModal">
                                <i class="bi bi-mic-fill me-1 text-danger"></i> <?= e(t('Voice Input')) ?>
                            </button>
                        </div>
                        <textarea class="form-control" id="complaint_description" name="description" rows="4"
                                  placeholder="<?= e(t('Describe findings, observations, and issues noted during inspection or grievance...')) ?>" required><?php echo e($old['description'] ?? ($old['description_english'] ?? '')); ?></textarea>
                        <div class="form-text small"><?= e(t('Type your complaint or click')) ?> <strong><?= e(t('Voice Input')) ?></strong> <?= e(t('to speak in English or Tamil.')) ?></div>
                    </div>
                   <!-- Assessment No -->
                    <div class="col-md-6">
                        <label class="form-label fw-semibold"><?= e(t('Assessment No')) ?> <span class="text-muted fw-normal"><?= e(t('(Optional)')) ?></span></label>
                        <input class="form-control" name="assessment_no" value="<?php echo e($old['assessment_no'] ?? ''); ?>" placeholder="<?= e(t('Enter assessment / tax number if available')) ?>">
                    </div>
                </div>
            </div>
        </section>

        <!-- 4. Multiple Attachments & Security Panel -->
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-bottom">
                <h2 class="h5 fw-bold mb-0 text-primary"><i class="bi bi-paperclip me-2"></i><?= e(t('4. Attachments & Verification')) ?></h2>
            </div>
            <div class="card-body p-4">
                <div class="row g-4">
                    <!-- Single Multiple-File Dropzone -->
                    <div class="col-lg-7">
                        <label class="form-label fw-semibold mb-2"><?= e(t('Upload Files, Photos & Videos')) ?></label>
                        <div class="file-dropzone border border-2 border-dashed rounded p-4 text-center bg-light" id="dropzoneContainer" style="cursor: pointer; transition: all 0.2s ease;">
                            <div class="mb-2"><i class="bi bi-cloud-arrow-up-fill text-primary display-5"></i></div>
                            <h6 class="fw-bold mb-1"><?= e(t('Click to browse or drag & drop files here')) ?></h6>
                            <p class="text-muted small mb-3">
                                <?= e(t('Supported formats:')) ?> <strong>PDF, DOC, DOCX, XLS, XLSX, JPG, JPEG, PNG, MP4, MOV, WEBM</strong><br>
                                <?= e(t('Maximum')) ?> <strong><?= e(t('5 files')) ?></strong>. <?= e(t('Documents/photos up to')) ?> <strong>5 MB</strong> <?= e(t('each.')) ?><br><?= e(t('Videos up to')) ?> <strong>20 MB</strong> <?= e(t('before compression, maximum')) ?> <strong><?= e(t('40 seconds')) ?></strong>.<br><?= e(t('Videos are compressed to at most half their original size on submission.')) ?>
                            </p>
                            <button type="button" class="btn btn-outline-primary btn-sm px-4 fw-semibold" id="browseFilesBtn">
                                <i class="bi bi-folder2-open me-1"></i> <?= e(t('Browse Files')) ?>
                            </button>
                            <input type="file" id="complaint_attachments" name="attachments[]" multiple class="d-none"
                                   accept=".pdf,.png,.jpg,.jpeg,.doc,.docx,.xls,.xlsx,.mp4,.mov,.webm">
                        </div>

                        <!-- Live File Previews -->
                        <div id="fileListPreview" class="mt-3"></div>
                    </div>

<?php if ($requiresComplaintCaptcha): ?>
                    <!-- Captcha Section -->
                    <div class="col-lg-5">
                        <label class="form-label fw-semibold mb-2"><?= e(t('Security Verification')) ?></label>
                        <div class="p-3 bg-light rounded border">
                            <div class="mb-3">
                                <label class="form-label small text-muted mb-1"><?= e(t('Security Code')) ?></label>
                                <div class="p-3 bg-white text-center rounded border font-monospace fs-3 fw-bold tracking-wider text-primary shadow-sm" style="letter-spacing: 6px;">
                                    <?php echo e($_SESSION['complaint_captcha']); ?>
                                </div>
                            </div>
                            <div>
                                <label class="form-label fw-semibold required"><?= e(t('Enter Above Code')) ?></label>
                                <input class="form-control form-control-lg" name="captcha_answer" placeholder="<?= e(t('Type the characters above')) ?>" autocomplete="off" required>
                                <div class="form-text small"><?= e(t('Case-insensitive verification.')) ?></div>
                            </div>
                        </div>
                    </div>
<?php endif; ?>
                </div>
            </div>
        </section>

        <!-- Submit Actions -->
        <div class="d-flex flex-wrap gap-3">
            <button class="btn btn-primary btn-lg px-5 fw-bold shadow" type="submit" <?= (!$requiresComplaintOtp || $otpFormRemaining) ? '' : 'disabled' ?>>
                <i class="bi bi-send-check-fill me-2"></i> <?= e(t('Submit Complaint')) ?>
            </button>
            <button class="btn btn-outline-secondary btn-lg px-4" type="reset">
                <i class="bi bi-arrow-counterclockwise me-1"></i> <?= e(t('Clear Form')) ?>
            </button>
        </div>
    </form>
</div>

<!-- ========================================================================= -->
<!-- Voice Input & Recording Modal (Matching Commissioner Inspection Portal)   -->
<!-- ========================================================================= -->
<div class="modal fade" id="voiceInputModal" tabindex="-1" aria-labelledby="voiceInputModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom py-3">
                <h5 class="modal-title fw-bold" id="voiceInputModalLabel">
                    <i class="bi bi-pencil-fill text-dark me-2"></i><?= e(t('Voice Input & Recording')) ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('Close')) ?>"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Select Language -->
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-muted mb-1"><?= e(t('Select Language:')) ?></label>
                    <select class="form-select form-select-lg" id="voiceLangSelect">
                        <option value="en-IN" selected>English (India)</option>
                        <option value="ta-IN">Tamil (தமிழ்)</option>
                    </select>
                </div>

                <!-- Status indicator -->
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-semibold text-muted" id="voiceStatusText"><?= e(t('Click Re-record or speak into your microphone...')) ?></span>
                    <span class="badge bg-secondary" id="voiceStatusBadge"><?= e(t('Idle')) ?></span>
                </div>

                <!-- Transcribed Text Box -->
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-muted mb-1"><?= e(t('Transcribed Text:')) ?></label>
                    <textarea class="form-control" id="voiceTranscribedText" rows="6"
                              placeholder="Your speech will appear here..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-top py-2 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-primary" id="btnVoiceReRecord">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> <?= e(t('Re-record')) ?>
                </button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-primary fw-semibold" id="btnVoiceUseText">
                        <i class="bi bi-check-lg me-1"></i> <?= e(t('Use Text')) ?>
                    </button>
                    <button type="button" class="btn btn-success fw-semibold" id="btnVoiceSaveRecording">
                        <i class="bi bi-save me-1"></i> <?= e(t('Save Recording')) ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script type="application/json" id="complaint-locality-data"><?php echo json_encode($localities, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?></script>
<script src="<?php echo e(url('assets/data/ward_boundaries.js?v=20261124')); ?>"></script>
<script>
(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const form = $('newComplaintForm'), location = $('location_name'), ward = $('ward_id'), zone = $('zone_id');
    const lat = $('latitude'), lon = $('longitude'), detect = $('use-complaint-location'), status = $('complaint-location-status');
    const requiresComplaintOtp=<?= $requiresComplaintOtp ? 'true' : 'false' ?>;
    let attachmentBusy=false, otpBusy=false, otpEpoch=0, submitting=false;
    const phone=$('mobile_no'), otpInput=$('complaint_otp'), sendOtpBtn=$('complaintSendOtp'), otpState=$('complaintOtpState');
    const submitBtn=form.querySelector('button[type="submit"]');
    let verifiedMobile=<?= json_encode($otpFormRemaining ? $otpFormMobile : '', JSON_HEX_TAG) ?>;
    let verifiedUntil=Date.now()+<?= (int)$otpFormRemaining ?>*1000;
    let resendUntil=0, issuedMobile='';
    function otpValid(){return !requiresComplaintOtp||(verifiedMobile!==''&&phone.value.trim()===verifiedMobile&&Date.now()<verifiedUntil);}
    function syncOtpSubmit(){
        submitBtn.disabled=attachmentBusy||otpBusy||submitting||!otpValid();
        if(!requiresComplaintOtp)return;
        const verified=otpValid();
        $('otp_verified').value=verified?'1':'0';
        sendOtpBtn.disabled=otpBusy||submitting||verified||Date.now()<resendUntil;
        otpInput.disabled=!verified && (issuedMobile!==phone.value.trim()||issuedMobile===''||submitting);
        otpInput.readOnly=otpBusy||verified;
        otpInput.classList.toggle('is-valid',verified);
        otpInput.placeholder=verified?'Verified':'6-digit OTP';
    }
    function otpNotice(msg,ok){otpState.textContent=msg;otpState.className='small mt-1 '+(ok?'text-success fw-semibold':'text-danger');}
    function invalidateOtp(){otpEpoch++;verifiedMobile='';verifiedUntil=0;issuedMobile='';otpInput.value='';otpNotice('Verify your mobile number before submitting.',false);syncOtpSubmit();}
    if(requiresComplaintOtp){
        phone.addEventListener('input',invalidateOtp);
        form.addEventListener('reset',()=>{invalidateOtp();setTimeout(syncOtpSubmit,0);});
    }
    async function complaintOtpRequest(verify){
        if(otpBusy||submitting||otpValid()||(!verify&&Date.now()<resendUntil))return;
        const mobile=phone.value.trim(), code=otpInput.value.trim(), epoch=otpEpoch;
        if(!/^[6-9]\d{9}$/.test(mobile)||(verify&&!/^\d{6}$/.test(code))){otpNotice(verify?'Enter a valid mobile number and six-digit OTP.':'Enter a valid 10-digit mobile number.',false);return;}
        if(verify&&issuedMobile!==mobile)return;
        if(!verify){verifiedMobile='';verifiedUntil=0;issuedMobile='';otpInput.value='';}
        otpBusy=true;syncOtpSubmit();
        if(verify){otpState.textContent='Verifying OTP…';otpState.className='small text-muted mt-1';}
        const body=new URLSearchParams({mobile:mobile,purpose:'complaint',csrf_token:form.querySelector('[name="csrf_token"]').value});
        if(verify)body.set('otp',code);
        try{
            const endpoint=verify?<?= json_encode(url('ajax/verify-otp.php'), JSON_HEX_TAG) ?>:<?= json_encode(url('ajax/send-otp.php'), JSON_HEX_TAG) ?>;
            const response=await fetch(endpoint,{method:'POST',body,credentials:'same-origin',cache:'no-store'});
            const data=await response.json();
            if(epoch!==otpEpoch||phone.value.trim()!==mobile)return;
            otpNotice(data.message||'OTP request failed.',!!data.ok);
            if(data.ok&&verify){verifiedMobile=mobile;verifiedUntil=Date.now()+Math.min(1800,Number(data.valid_seconds)||0)*1000;otpInput.value='';}
            if(data.ok&&!verify){issuedMobile=mobile;resendUntil=Date.now()+60000;}
            if(verify&&!data.ok)otpInput.value='';
        }catch(e){if(epoch===otpEpoch){if(verify)otpInput.value='';otpNotice('OTP request failed. Please try again.',false);}}
        finally{otpBusy=false;syncOtpSubmit();if(epoch===otpEpoch&&issuedMobile===mobile&&!otpValid()&&!otpInput.disabled)otpInput.focus();}
    }
    if(requiresComplaintOtp){
        sendOtpBtn.addEventListener('click',()=>complaintOtpRequest(false));
        otpInput.addEventListener('input',()=>{
            if(otpBusy||otpValid())return;
            otpInput.value=otpInput.value.replace(/\D/g,'').slice(0,6);
            if(/^\d{6}$/.test(otpInput.value))complaintOtpRequest(true);
        });
        otpInput.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();if(/^\d{6}$/.test(otpInput.value))complaintOtpRequest(true);}});
        form.addEventListener('submit',e=>{
            if(!otpValid()||otpBusy){e.preventDefault();otpNotice('Verify your mobile number before submitting.',false);phone.focus();}
        },true);
        setInterval(()=>{if(verifiedMobile&&Date.now()>=verifiedUntil)invalidateOtp();else syncOtpSubmit();},1000);
    }
    syncOtpSubmit();
    const localityRows = JSON.parse($('complaint-locality-data').textContent || '[]') || [];
    const localityMap = new Map();
    const key = s => String(s).trim().toLocaleLowerCase();
    for (const row of localityRows) {
        const k = key(row.name);
        if (!localityMap.has(k)) localityMap.set(k, {name: row.name, wards: new Set()});
        localityMap.get(k).wards.add(String(row.ward_id));
    }
    const suggestions = $('complaint-localities');

    function syncZone() {
        zone.value = ward.selectedOptions[0]?.dataset.zoneId || '';
    }

    function selectWard(id) {
        if (![...ward.options].some(o => o.value === String(id))) return false;
        ward.value = String(id);
        syncZone();
        return true;
    }

    let locationRevision = 0, gpsGeneration = 0;

    function invalidateGps() {
        gpsGeneration++;
        lat.value = '';
        lon.value = '';
    }

    let visibleRows = [];
    let activeIndex = -1;
    let selectedLocality = null;

    function hideSuggestions() {
        suggestions.classList.remove('show');
        suggestions.replaceChildren();
        location.setAttribute('aria-expanded', 'false');
        location.removeAttribute('aria-activedescendant');
        visibleRows = [];
        activeIndex = -1;
    }

    function chooseLocality(row) {
        if (!selectWard(row.ward_id)) return;

        locationRevision++;
        invalidateGps();

        location.value = row.name;
        selectedLocality = row;

        if (status) status.style.display = 'none';

        $('locality-help').textContent =
            'Ward and Zone matched from the existing locality master. Please verify.';

        hideSuggestions();
        location.focus();
    }

    function showSuggestions() {
        hideSuggestions();

        const query = key(location.value);

        if (!query) return;

        const wardQuery = query.match(/^(?:ward\s*[-(]?\s*)?([0-9]{1,2})\s*\)?$/i);
const wardNumber = wardQuery ? Number(wardQuery[1]) : 0;

const matchRank = row => {
    const name = key(row.name);
    const wardLabel = key(row.ward_no);
    const wardDigits = wardLabel.replace(/\D/g, '');

    if (name.startsWith(query)) return 0;

    if (
        wardNumber >= 1 &&
        wardNumber <= 60 &&
        Number(wardDigits) === wardNumber
    ) return 1;

    if (name.includes(query)) return 2;
    if (wardLabel.includes(query)) return 3;

    return -1;
};

visibleRows = localityRows
    .map(row => ({row, rank: matchRank(row)}))
    .filter(item => item.rank >= 0)
    .sort((a, b) =>
        a.rank - b.rank ||
        key(a.row.name).localeCompare(key(b.row.name)) ||
        String(a.row.ward_no).localeCompare(String(b.row.ward_no))
    )
    .map(item => item.row);

        if (!visibleRows.length) return;

        visibleRows.forEach((row, index) => {
            const item = document.createElement('div');

            item.className = 'dropdown-item text-wrap';
            item.style.cursor = 'pointer';
            item.id = 'locality-option-' + index;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', 'false');

            item.textContent =
                row.name + ' (' + row.ward_no + ')';

            item.addEventListener('mousedown', e => {
                e.preventDefault();
            });

            item.addEventListener('click', () => {
                chooseLocality(row);
            });

            suggestions.appendChild(item);
        });

        suggestions.classList.add('show');
        location.setAttribute('aria-expanded', 'true');
    }

    location.addEventListener('input', () => {
        locationRevision++;
        selectedLocality = null;
        showSuggestions();
    });

    location.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            hideSuggestions();
            return;
        }

        if (!visibleRows.length) return;

        const items = suggestions.querySelectorAll('[role="option"]');

        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();

            const step = e.key === 'ArrowDown' ? 1 : -1;

            activeIndex = activeIndex < 0
                ? (step === 1 ? 0 : items.length - 1)
                : (activeIndex + step + items.length) % items.length;

            items.forEach((item, i) => {
                item.classList.toggle('active', i === activeIndex);
                item.setAttribute('aria-selected', String(i === activeIndex));
            });

            location.setAttribute(
                'aria-activedescendant',
                items[activeIndex].id
            );

            items[activeIndex].scrollIntoView({block: 'nearest'});
        }

        if (e.key === 'Enter' && activeIndex >= 0) {
            e.preventDefault();
            chooseLocality(visibleRows[activeIndex]);
        }
    });

    location.addEventListener('blur', () => {
        setTimeout(() => {
            if (document.activeElement !== location) hideSuggestions();
        }, 180);
    });

    form?.addEventListener('reset', () => {
        locationRevision++;
        selectedLocality = null;
        hideSuggestions();
    });

    location.addEventListener('change', () => {
        if (selectedLocality &&
            key(selectedLocality.name) === key(location.value)) return;

        const match = localityMap.get(key(location.value));

        if (match?.wards.size === 1) {
            const id = [...match.wards][0];

            if (ward.value !== id) invalidateGps();

            selectWard(id);

            $('locality-help').textContent =
                'Ward and Zone matched from the existing locality master. Please verify.';
        } else if (match?.wards.size > 1) {
            $('locality-help').textContent =
                'This locality exists in multiple wards. Please select your correct Ward.';
        } else {
            $('locality-help').textContent =
                'Please verify your Ward and Zone manually.';
        }
    });

    ward.addEventListener('change', () => { locationRevision++; invalidateGps(); syncZone(); });
    zone.addEventListener('change', () => {
        locationRevision++; invalidateGps();
        if (ward.selectedOptions[0]?.dataset.zoneId !== zone.value) ward.value = '';
    });
    function showStatus(message, type = 'info') {
        status.className = 'alert alert-' + type + ' py-2 px-3 small mb-3';
        status.textContent = message; status.style.display = 'block';
    }
    function inside(point, ring) {
        let hit = false;
        for (let i=0,j=ring.length-1;i<ring.length;j=i++) {
            const [x,y] = ring[i], [xx,yy] = ring[j];
            if ((y>point[1]) !== (yy>point[1]) && point[0] < (xx-x)*(point[1]-y)/(yy-y)+x) hit=!hit;
        }
        return hit;
    }
    function gisWard(latitude, longitude) {
        if (typeof WARD_GEOJSON === 'undefined') return '';
        for (const f of WARD_GEOJSON.features || []) {
            const g = f.geometry; if (!g) continue;
            const polygons = g.type === 'Polygon' ? [g.coordinates] : g.type === 'MultiPolygon' ? g.coordinates : [];
            if (polygons.some(p => p[0] && inside([longitude,latitude],p[0]) && !p.slice(1).some(r => inside([longitude,latitude],r)))) {
                const n = parseInt(f.properties?.Ward_Numbe || f.properties?.Name,10);
                return [...ward.options].find(o => Number(o.dataset.wardNo?.match(/\d+/)?.[0]) === n)?.value || '';
            }
        }
        return '';
    }
    let busy = false;
    async function capture() {
        if (busy) return;
        if (!navigator.geolocation) return showStatus('GPS unavailable. Enter locality and select Ward manually.','warning');
        busy = true; detect.disabled = true;
        const generation = ++gpsGeneration, revision = locationRevision;
        showStatus('Capturing GPS location…');
        try {
            const pos = await new Promise((resolve,reject) => navigator.geolocation.getCurrentPosition(resolve,reject,{enableHighAccuracy:true,timeout:15000,maximumAge:0}));
            if (generation !== gpsGeneration || revision !== locationRevision) return;
            const c = pos.coords; lat.value=c.latitude.toFixed(7); lon.value=c.longitude.toFixed(7);
            const localWard = gisWard(c.latitude,c.longitude);
            if (localWard) selectWard(localWard);
            const body = new FormData();
            body.append('latitude',String(c.latitude)); body.append('longitude',String(c.longitude)); body.append('accuracy',String(c.accuracy));
            body.append('csrf_token',form.querySelector('[name="csrf_token"]')?.value || document.querySelector('meta[name="csrf-token"]')?.content || '');
            const controller = new AbortController(); const timer = setTimeout(() => controller.abort(),15000);
            let data;
            try {
                const response = await fetch(new URL('ajax/street-gps.php', window.location.href).href,{method:'POST',body,credentials:'same-origin',signal:controller.signal});
                data = await response.json();
            } finally { clearTimeout(timer); }
            if (generation !== gpsGeneration || revision !== locationRevision) return;
            if (data.ok && data.ward_id && data.confident !== false && !localWard) selectWard(data.ward_id);
            const address = data.ok ? String(data.locality || data.display_name || '').trim() : '';
            if (address && !location.value.trim()) location.value = address;
            if (data.ok && (localWard || (data.ward_id && data.confident !== false))) {
                showStatus(address ? 'GPS captured. Verify locality, Ward and Zone before submitting.' : 'GPS matched a Ward. Please enter your exact locality or landmark.',address?'success':'warning');
            } else showStatus('GPS captured. '+(data.message || 'Please verify locality, Ward and Zone manually.'),'warning');
        } catch (e) {
            if (generation === gpsGeneration) showStatus(e.code === 1 ? 'Location permission denied. Enter locality and Ward manually.' : 'GPS or address lookup unavailable. Enter locality and verify Ward manually.','warning');
        } finally { busy=false; detect.disabled=false; }
    }
    detect.addEventListener('click',capture);
    if (ward.value) syncZone();
    // Capture is user-triggered so an existing complaint location is never overwritten on load.

    const modal = $('voiceInputModal'), transcript = $('voiceTranscribedText'), desc = $('complaint_description');
    const lang = $('voiceLangSelect'), badge = $('voiceStatusBadge'), voiceStatus = $('voiceStatusText');
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    let active = null, applied = false, opened = false;
    function voiceState(message, state, color) { voiceStatus.textContent=message; badge.textContent=state; badge.className='badge bg-'+color; }
    function cancelVoice() {
        const previous=active; active=null;
        if (previous) { previous.onresult=null; previous.onend=null; previous.onerror=null; previous.onstart=null; try { previous.abort(); } catch (_) {} }
    }
    function startVoice() {
        cancelVoice(); transcript.value=''; applied=false;
        if (!Recognition) return voiceState('Voice input is unavailable in this browser. Please type or use Chrome / Edge.','Unavailable','secondary');
        const rec = new Recognition(); active=rec;
        rec.lang=lang.value; rec.continuous=true; rec.interimResults=true; rec.maxAlternatives=1;
        rec.onstart=()=>{if(active===rec) voiceState('Speak into your microphone.','Listening','danger');};
        rec.onresult=event=>{
            if(active!==rec) return;
            // Results are cumulative; rebuild from each indexed result instead of appending it repeatedly.
            transcript.value=Array.from(event.results,r=>r[0].transcript.trim()).filter(Boolean).join(' ');
        };
        rec.onerror=event=>{if(active===rec) {active=null; voiceState('Voice input: '+event.error+'. Click Re-record to retry.','Paused','secondary');}};
        rec.onend=()=>{if(active===rec){active=null;voiceState('Review the text or click Re-record.','Ready','success');}};
        try { rec.start(); } catch(e) {active=null;voiceState('Unable to start microphone. Click Re-record.','Paused','secondary');}
    }
    modal.addEventListener('shown.bs.modal',()=>{opened=true;startVoice();});
    modal.addEventListener('hide.bs.modal',()=>{opened=false;cancelVoice();});
    lang.addEventListener('change',()=>{if(opened)startVoice();});
    $('btnVoiceReRecord').addEventListener('click',startVoice);
    function useVoice() {
        if(applied) return;
        const text=transcript.value.trim(); if(!text) return voiceState('No text recorded. Speak or type your text.','Idle','secondary');
        applied=true; cancelVoice(); desc.value=[desc.value.trim(),text].filter(Boolean).join('\n');
        transcript.value=''; window.bootstrap?.Modal.getInstance(modal)?.hide();
    }
    $('btnVoiceUseText').addEventListener('click',useVoice);
    $('btnVoiceSaveRecording').addEventListener('click',useVoice);

    // Preserve multiple attachment selection, validation, preview and removal.
    const files=$('complaint_attachments'), drop=$('dropzoneContainer'), preview=$('fileListPreview');
    let selected=[];
    function renderFiles() {
        const transfer=new DataTransfer(); selected.forEach(f=>transfer.items.add(f)); files.files=transfer.files;
        preview.replaceChildren();
        selected.forEach((f,i)=>{
            const row=document.createElement('div'); row.className='d-flex align-items-center justify-content-between border rounded p-2 mb-2';
            const label=document.createElement('span'); label.className='small text-break'; label.textContent=f.name+' ('+(f.size/1024/1024).toFixed(2)+' MB)';
            const remove=document.createElement('button'); remove.type='button'; remove.className='btn btn-sm btn-outline-danger'; remove.textContent='Remove';
            remove.addEventListener('click',()=>{selected.splice(i,1);renderFiles();}); row.append(label,remove);preview.append(row);
        });
    }
    function videoDuration(file) {
        return new Promise((resolve,reject)=>{
            const video=document.createElement('video'), source=URL.createObjectURL(file);
            const finish=(ok)=>{clearTimeout(timer);const duration=video.duration;video.removeAttribute('src');video.load();URL.revokeObjectURL(source);ok?resolve(duration):reject(new Error('Cannot read video duration.'));};
            const timer=setTimeout(()=>finish(false),8000);
            video.preload='metadata'; video.onloadedmetadata=()=>finish(true);video.onerror=()=>finish(false);video.src=source;
        });
    }
    async function addFiles(incoming) {
        const batch=Array.from(incoming);
        if(attachmentBusy){renderFiles();return;}
        attachmentBusy=true;
        const submit=form.querySelector('button[type="submit"]'); submit.disabled=true;
        try {
        const errors=[];
        for(const f of batch) {
            if(selected.some(x=>x.name===f.name&&x.size===f.size&&x.lastModified===f.lastModified))continue;
            if(selected.length>=5){errors.push('Maximum 5 attachments allowed.');break;}
            const isVideo=/\.(mp4|mov|webm)$/i.test(f.name);
            if(isVideo){
                if(f.size>20*1024*1024){errors.push(f.name+': video exceeds 20 MB.');continue;}
                try {const duration=await videoDuration(f);if(Number.isFinite(duration)&&duration>40){errors.push(f.name+': video exceeds 40 seconds.');continue;}} catch(e) { /* Server FFprobe verifies formats the browser cannot play. */ }
            } else if(!/\.(pdf|png|jpe?g|docx?|xlsx?)$/i.test(f.name)||f.size>5*1024*1024){errors.push(f.name+': unsupported format or larger than 5 MB.');continue;}
            selected.push(f);
        }
        renderFiles(); if(errors.length)alert(errors.join('\n'));
        } finally {attachmentBusy=false;syncOtpSubmit();}
    }
    form.addEventListener('submit',e=>{if(attachmentBusy||submitting){e.preventDefault();return;} if(!e.defaultPrevented){submitting=true;if(selected.some(f=>/\.(mp4|mov|webm)$/i.test(f.name)))submitBtn.textContent='Uploading and compressing video…';syncOtpSubmit();}});
    $('browseFilesBtn').addEventListener('click',()=>files.click());
    drop.addEventListener('click',e=>{if(e.target!==files&&!e.target.closest('button'))files.click();});
    files.addEventListener('change',()=>addFiles(files.files));
    for(const event of ['dragover','dragenter'])drop.addEventListener(event,e=>{e.preventDefault();drop.classList.add('border-primary');});
    drop.addEventListener('dragleave',()=>drop.classList.remove('border-primary'));
    drop.addEventListener('drop',e=>{e.preventDefault();drop.classList.remove('border-primary');addFiles(e.dataTransfer.files);});
    form.addEventListener('reset',()=>{gpsGeneration++;locationRevision++;cancelVoice();selected=[];setTimeout(()=>{renderFiles();syncZone();status.style.display='none';},0);});
})();

</script>
<?php if ($canSelectSubmissionSource): ?>
<script>
(function(){
    const source=document.getElementById('submission_source');
    const panel=document.getElementById('submission-source-detail-panel');
    const input=document.getElementById('submission_source_detail');
    const label=document.getElementById('submission-source-detail-label');
    if(!source||!panel||!input||!label)return;
    const fields=<?=json_encode($submissionDetailFields,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR)?>;
    let previous=source.value;
    function sync(clear){
        const field=fields[source.value];
        if(clear&&source.value!==previous)input.value='';
        previous=source.value;
        panel.hidden=!field;
        input.disabled=!field;
        if(!field){input.value='';return;}
        label.textContent=field.label;
        input.placeholder=field.placeholder;
    }
    source.addEventListener('change',()=>sync(true));
    source.form.addEventListener('reset',()=>setTimeout(()=>sync(true),0));
    sync(false);
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
