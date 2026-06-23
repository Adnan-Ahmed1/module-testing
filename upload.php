<?php
/**
 * upload.php – REST API for image upload & background removal
 *
 * Endpoints (via POST):
 *   action=upload       – upload one or more images
 *   action=remove_bg    – run AI background removal on an uploaded image
 *   action=download     – serve the output file for download
 */

require_once __DIR__ . '/config.php';

// Prevent execution timeouts during AI processing
set_time_limit(300);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

// Handle preflight OPTIONS requests immediately
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ─── Router ─────────────────────────────────────────────
$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {
    case 'upload':
        handleUpload();
        break;
    case 'remove_bg':
        handleRemoveBg();
        break;
    case 'download':
        handleDownload();
        break;
    default:
        jsonResponse(400, ['success' => false, 'error' => 'Invalid action']);
}

/* =========================================================
   UPLOAD
   ========================================================= */
function handleUpload(): void {
    if (empty($_FILES['images'])) {
        jsonResponse(400, ['success' => false, 'error' => 'No files uploaded']);
    }

    $files   = reArrayFiles($_FILES['images']);
    $results = [];

    if (count($files) > MAX_BATCH_FILES) {
        jsonResponse(400, ['success' => false, 'error' => 'Maximum ' . MAX_BATCH_FILES . ' files allowed']);
    }

    foreach ($files as $file) {
        // --- Validate upload error ---
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'Upload error code ' . $file['error']];
            continue;
        }

        // --- Validate file size ---
        if ($file['size'] > MAX_FILE_SIZE) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'File too large (max 20 MB)'];
            continue;
        }

        // --- Validate extension ---
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_EXTENSIONS, true)) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'Invalid file extension'];
            continue;
        }

        // --- Validate MIME type via finfo ---
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ALLOWED_TYPES, true)) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'Invalid file type'];
            continue;
        }

        // --- Verify it's a real image ---
        $imageInfo = @getimagesize($file['tmp_name']);
        if ($imageInfo === false) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'File is not a valid image'];
            continue;
        }

        // --- Generate unique filename ---
        $uniqueName = bin2hex(random_bytes(16)) . '.' . $ext;
        $destPath   = UPLOAD_DIR . $uniqueName;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            $results[] = ['success' => false, 'name' => $file['name'], 'error' => 'Failed to save file'];
            continue;
        }

        logMessage('INFO', "Uploaded: {$file['name']} → {$uniqueName}");

        // Automatically detect image type and confidence on upload
        $type = 'photo';
        $confidence = 100;
        try {
            $detection = detect_image_type($destPath);
            $type = $detection['type'];
            $confidence = $detection['confidence'];
        } catch (Exception $e) {
            logMessage('ERROR', "Detection failed on upload for {$uniqueName}: " . $e->getMessage());
        }

        $results[] = [
            'success'  => true,
            'name'     => $file['name'],
            'filename' => $uniqueName,
            'width'    => $imageInfo[0],
            'height'   => $imageInfo[1],
            'url'      => 'uploads/' . $uniqueName,
            'detected_type' => $type,
            'detected_confidence' => $confidence,
        ];
    }

    jsonResponse(200, ['success' => true, 'files' => $results]);
}

/* =========================================================
   BACKGROUND REMOVAL (calls Python)
   ========================================================= */
function handleRemoveBg(): void {
    $filename = $_POST['filename'] ?? '';
    $lasso    = $_POST['lasso']    ?? '';   // JSON encoded lasso coordinates
    $userSelectedType = $_POST['image_type'] ?? ''; // 'photo', 'logo', or 'auto'

    if (empty($filename)) {
        jsonResponse(400, ['success' => false, 'error' => 'No filename specified']);
    }

    // Sanitize filename – allow only alnum, dots, hyphens
    $filename = basename($filename);
    if (!preg_match('/^[a-f0-9]+\.(jpg|jpeg|png|webp)$/i', $filename)) {
        jsonResponse(400, ['success' => false, 'error' => 'Invalid filename format']);
    }

    $inputPath = UPLOAD_DIR . $filename;
    if (!file_exists($inputPath)) {
        jsonResponse(404, ['success' => false, 'error' => 'File not found']);
    }

    // Output filename
    $outputName = pathinfo($filename, PATHINFO_FILENAME) . '_nobg.png';
    $outputPath = OUTPUT_DIR . $outputName;

    // Pass lasso data via a temporary JSON file (avoids shell escaping issues)
    $lassoFile = '';
    if (!empty($lasso)) {
        $lassoFile = UPLOAD_DIR . pathinfo($filename, PATHINFO_FILENAME) . '_lasso.json';
        file_put_contents($lassoFile, $lasso);
    }

    try {
        // Main flow:
        // if user_selected_type is not 'auto', use it; else run detect_image_type()
        $imageType = '';
        if ($userSelectedType === 'photo' || $userSelectedType === 'logo') {
            $imageType = $userSelectedType;
        } else {
            $detection = detect_image_type($inputPath);
            $imageType = $detection['type'];
        }

        $pyResult = [];
        if ($imageType === 'logo') {
            $pyResult = process_logo($inputPath, $outputPath, $lassoFile);
        } else {
            $pyResult = process_photo($inputPath, $outputPath, $lassoFile);
        }

        // Clean up lasso temp file
        if ($lassoFile && file_exists($lassoFile)) {
            @unlink($lassoFile);
        }

        if (!file_exists($outputPath)) {
            jsonResponse(500, ['success' => false, 'error' => 'Output file was not created']);
        }

        jsonResponse(200, [
            'success'         => true,
            'output_url'      => 'output/' . $outputName,
            'filename'        => $outputName,
            'original_width'  => $pyResult['original_width'] ?? ($pyResult['width'] ?? 0),
            'original_height' => $pyResult['original_height'] ?? ($pyResult['height'] ?? 0),
            'width'           => $pyResult['width'] ?? 0,
            'height'          => $pyResult['height'] ?? 0,
            'crop_box'        => $pyResult['crop_box'] ?? null,
        ]);

    } catch (Exception $e) {
        // Clean up lasso temp file
        if ($lassoFile && file_exists($lassoFile)) {
            @unlink($lassoFile);
        }
        logMessage('ERROR', "Background removal failed: " . $e->getMessage());
        jsonResponse(500, [
            'success' => false,
            'error'   => 'Background removal failed',
            'details' => $e->getMessage(),
        ]);
    }
}

/**
 * Detect image type using Python script
 */
function detect_image_type(string $inputPath): array {
    $scriptPath = ROOT_DIR . '/process.py';
    $cmd = sprintf(
        '%s %s --input %s --detect 2>&1',
        escapeshellarg(PYTHON_BIN),
        escapeshellarg($scriptPath),
        escapeshellarg($inputPath)
    );

    logMessage('INFO', "Executing detect: {$cmd}");

    $output     = [];
    $returnCode = 0;
    exec($cmd, $output, $returnCode);

    $outputStr = implode("\n", $output);
    logMessage('INFO', "Python detect output (code {$returnCode}): {$outputStr}");

    if ($returnCode !== 0) {
        throw new Exception("Detection failed: " . $outputStr);
    }

    $result = json_decode($outputStr, true);
    if (!$result || !isset($result['type']) || !isset($result['confidence'])) {
        throw new Exception("Invalid JSON returned from detection: " . $outputStr);
    }

    return $result;
}

/**
 * Process image with Photo pipeline (rembg/U2-Net)
 */
function process_photo(string $inputPath, string $outputPath, string $lassoFile): array {
    $scriptPath = ROOT_DIR . '/process.py';
    $cmd = sprintf(
        '%s %s --input %s --output %s --pipeline photo',
        escapeshellarg(PYTHON_BIN),
        escapeshellarg($scriptPath),
        escapeshellarg($inputPath),
        escapeshellarg($outputPath)
    );

    if (!empty($lassoFile)) {
        $cmd .= ' --lasso ' . escapeshellarg($lassoFile);
    }

    $cmd .= ' 2>&1';

    logMessage('INFO', "Executing process_photo: {$cmd}");

    $output     = [];
    $returnCode = 0;
    exec($cmd, $output, $returnCode);

    $outputStr = implode("\n", $output);
    logMessage('INFO', "Python process_photo output (code {$returnCode}): {$outputStr}");

    if ($returnCode !== 0) {
        throw new Exception("Photo processing failed: " . $outputStr);
    }

    $result = json_decode($outputStr, true);
    return is_array($result) ? $result : [];
}

/**
 * Process image with Logo pipeline (OpenCV color-based background removal)
 */
function process_logo(string $inputPath, string $outputPath, string $lassoFile): array {
    $scriptPath = ROOT_DIR . '/process.py';
    $cmd = sprintf(
        '%s %s --input %s --output %s --pipeline logo',
        escapeshellarg(PYTHON_BIN),
        escapeshellarg($scriptPath),
        escapeshellarg($inputPath),
        escapeshellarg($outputPath)
    );

    if (!empty($lassoFile)) {
        $cmd .= ' --lasso ' . escapeshellarg($lassoFile);
    }

    $cmd .= ' 2>&1';

    logMessage('INFO', "Executing process_logo: {$cmd}");

    $output     = [];
    $returnCode = 0;
    exec($cmd, $output, $returnCode);

    $outputStr = implode("\n", $output);
    logMessage('INFO', "Python process_logo output (code {$returnCode}): {$outputStr}");

    if ($returnCode !== 0) {
        throw new Exception("Logo processing failed: " . $outputStr);
    }

    $result = json_decode($outputStr, true);
    return is_array($result) ? $result : [];
}

/* =========================================================
   DOWNLOAD
   ========================================================= */
function handleDownload(): void {
    $filename = basename($_GET['file'] ?? '');
    $path     = OUTPUT_DIR . $filename;

    if (!$filename || !file_exists($path)) {
        http_response_code(404);
        echo 'File not found';
        exit;
    }

    header('Content-Type: image/png');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/* =========================================================
   HELPER: Re-arrange $_FILES for multi-upload
   ========================================================= */
function reArrayFiles(array $filePost): array {
    $isMulti = is_array($filePost['name']);
    $result  = [];

    if ($isMulti) {
        $count = count($filePost['name']);
        for ($i = 0; $i < $count; $i++) {
            $result[] = [
                'name'     => $filePost['name'][$i],
                'type'     => $filePost['type'][$i],
                'tmp_name' => $filePost['tmp_name'][$i],
                'error'    => $filePost['error'][$i],
                'size'     => $filePost['size'][$i],
            ];
        }
    } else {
        $result[] = $filePost;
    }

    return $result;
}
?>
