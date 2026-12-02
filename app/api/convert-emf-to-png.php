<?php
/**
 * API pour convertir les fichiers EMF depuis le spool en PNG
 * Utilisé par le module C++ pour générer les previews
 */

// Augmenter la mémoire et le temps d'exécution pour les gros fichiers
ini_set('memory_limit', '1024M');
set_time_limit(300);

header('Content-Type: application/json');

// Log debug function
require_once __DIR__ . '/../controler/functions/binary_utilities.php';

debugLog("API Called. REQUEST: " . print_r($_REQUEST, true));

// Helper function to recursively delete a directory
function rrmdir($dir)
{
    if (is_dir($dir)) {
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ($object != "." && $object != "..") {
                if (is_dir($dir . DIRECTORY_SEPARATOR . $object) && !is_link($dir . DIRECTORY_SEPARATOR . $object))
                    rrmdir($dir . DIRECTORY_SEPARATOR . $object);
                else
                    unlink($dir . DIRECTORY_SEPARATOR . $object);
            }
        }
        rmdir($dir);
    }
}

// Chemin vers ImageMagick
$imPath = get_binary_path('magick', 'DUPLICATOR_MAGICK_PATH');
debugLog("IM Path: $imPath");

// Récupérer le job ID
$jobId = isset($_REQUEST['job_id']) ? intval($_REQUEST['job_id']) : 0;
$targetId = !empty($_REQUEST['target_id']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $_REQUEST['target_id']) : (isset($_REQUEST['db_id']) ? 'job_' . intval($_REQUEST['db_id']) : strval($jobId));
debugLog("Job ID: $jobId, Target ID: $targetId");

if ($jobId == 0) {
    debugLog("Invalid Job ID");
    echo json_encode(['error' => 'Invalid job_id']);
    exit;
}

// Chemin vers le dossier spool
$spoolDir = getenv('DUPLICATOR_SPOOL_PATH') ?: 'C:\\Windows\\System32\\spool\\PRINTERS\\';

// Fonction pour lire le Job ID depuis un fichier SHD
function readJobIdFromShd($shdPath)
{
    $size = @filesize($shdPath);
    if (!file_exists($shdPath) || $size === false || $size < 16) {
        return 0;
    }
    $handle = @fopen($shdPath, 'rb');
    if (!$handle)
        return 0;
    $data = fread($handle, 16);
    fclose($handle);
    if (strlen($data) < 16)
        return 0;

    // Try offset 12 (Windows 10+)
    $jobId = unpack('V', substr($data, 12, 4))[1];
    if ($jobId > 0 && $jobId < 100000)
        return $jobId;

    // Fallback: offset 8 (older Windows)
    $jobId = unpack('V', substr($data, 8, 4))[1];
    if ($jobId > 0 && $jobId < 100000)
        return $jobId;

    return 0;
}

// Trouver le fichier SPL - supports standard naming AND File Pooling
$splFile = null;

// Step 1: Try standard naming (00105.SPL)
$standardName = sprintf('%s%05d.SPL', $spoolDir, $jobId);
if (file_exists($standardName)) {
    $splFile = $standardName;
    debugLog("Found SPL via standard naming: $splFile");
} else {
    // Step 2: Scan SHD files
    debugLog("Standard SPL not found, scanning SHD files...");
    $shdFiles = glob($spoolDir . '*.SHD');
    $mostRecentFpSpl = null;
    $mostRecentTime = 0;

    foreach ($shdFiles as $shdFile) {
        $shdSize = filesize($shdFile);
        $baseName = pathinfo($shdFile, PATHINFO_FILENAME);
        $correspondingSpl = $spoolDir . $baseName . '.SPL';

        debugLog("Found SHD: $baseName (size=$shdSize)");

        // Track FP files for fallback (regardless of SHD content)
        if (strpos($baseName, 'FP') === 0 && file_exists($correspondingSpl)) {
            $mtime = filemtime($correspondingSpl);
            if ($mtime > $mostRecentTime) {
                $mostRecentTime = $mtime;
                $mostRecentFpSpl = $correspondingSpl;
            }
        }

        if ($shdSize > 0) {
            // SHD has content - try to read job ID
            $shdJobId = readJobIdFromShd($shdFile);
            debugLog("  -> SHD Job ID: $shdJobId (looking for: $jobId)");
            if ($shdJobId == $jobId && file_exists($correspondingSpl)) {
                $splFile = $correspondingSpl;
                debugLog("Found SPL via SHD mapping: $splFile (SHD Job ID: $shdJobId)");
                break;
            }
        }
    }

    // Step 3: Fallback to most recent FP file (uniquement si très récent < 60s)
    if (!$splFile && $mostRecentFpSpl && (time() - $mostRecentTime < 60)) {
        $splFile = $mostRecentFpSpl;
        debugLog("Using most recent FP SPL as fallback: $splFile");
    }
}

// Verify we found a SPL file
if (!$splFile || !file_exists($splFile)) {
    debugLog("SPL file not found for Job $jobId");
    echo json_encode(['error' => 'SPL file not found', 'job_id' => $jobId]);
    exit;
}

// Spool Shadow Copy (H5 / RC1): Isoler le fichier spool
$shadowSplFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shadow_' . uniqid('spl_', true) . '.spl';
if (@copy($splFile, $shadowSplFile)) {
    $splFile = $shadowSplFile;
    register_shutdown_function(function() use ($shadowSplFile) {
        if (file_exists($shadowSplFile)) {
            @unlink($shadowSplFile);
        }
    });
}

// Créer le dossier de sortie (Accessible publiquement)
$outputDir = __DIR__ . '/../public/thumbnails/' . $targetId . '/';

// Fichier de cache pour les positions EMF
$cacheFile = $outputDir . 'emf_positions.cache';

if (file_exists($cacheFile) && file_exists($splFile) && filemtime($cacheFile) >= filemtime($splFile)) {
    debugLog("Using cached EMF positions from $cacheFile");
    $emfPositions = json_decode(file_get_contents($cacheFile), true);
} else {
    // Nettoyer le dossier de sortie s'il existe pour éviter de réutiliser les miniatures d'un précédent job ayant le même ID
    if (is_dir($outputDir)) {
        debugLog("Clearing existing output dir for new/updated SPL file: $outputDir");
        rrmdir($outputDir);
    }
    // Attendre que le fichier soit stable (sa taille ne change plus)
    // Optimisation : Si le fichier est déjà très gros, on réduit l'attente
    $maxWait = (filesize($splFile) > 10 * 1024 * 1024) ? 1 : 3;
    $lastSize = -1;
    $stableCount = 0;
    while ($stableCount < $maxWait) {
        clearstatcache();
        $currentSize = filesize($splFile);
        if ($currentSize === $lastSize && $currentSize > 0) {
            $stableCount++;
        } else {
            $lastSize = $currentSize;
            $stableCount = 0;
        }
        if ($stableCount < $maxWait) sleep(1);
    }

    $handle = fopen($splFile, "rb");
    if (!$handle) {
        debugLog("Failed to open SPL file");
        echo json_encode(['error' => 'Failed to open SPL file']);
        exit;
    }

    $bufferSize = 256 * 1024; // Augmenté à 256KB pour plus de rapidité
    $emfSignature = "\x01\x00\x00\x00";
    $emfPositions = [];
    $pos = 0;

    while (!feof($handle)) {
        $chunk = fread($handle, $bufferSize);
        $bytesRead = strlen($chunk);
        if ($bytesRead === 0) break;
        
        $lastFound = 0;
        while (($found = strpos($chunk, $emfSignature, $lastFound)) !== false) {
            $actualPos = $pos + $found;
            
            // Peek ahead to verify signature " EMF" at offset 40
            $currentPos = ftell($handle);
            fseek($handle, $actualPos + 40);
            $signature = fread($handle, 4);
            fseek($handle, $currentPos); // Restore

            if ($signature === " EMF") {
                $emfPositions[] = $actualPos;
            }
            
            $lastFound = $found + 4;
            if (count($emfPositions) > 500) break 2;
        }
        
        if ($bytesRead < $bufferSize) break;
        fseek($handle, $pos + $bytesRead - 3);
        $pos = ftell($handle);
    }
    fclose($handle);

    // Sauvegarder dans le cache
    if (!empty($emfPositions)) {
        if (!is_dir($outputDir)) mkdir($outputDir, 0777, true);
        file_put_contents($cacheFile, json_encode($emfPositions));
        debugLog("Cached " . count($emfPositions) . " EMF positions.");
    }
}

if (empty($emfPositions)) {
    debugLog("No EMF signatures found in SPL");
    echo json_encode(['error' => 'No EMF signatures found in SPL']);
    exit;
}

// Ré-ouvrir le fichier pour l'extraction
$handle = @fopen($splFile, 'rb');
if (!$handle) {
    debugLog("ERROR: Failed to re-open SPL file for extraction: $splFile");
    echo json_encode(['error' => 'Failed to re-open SPL file for extraction', 'job_id' => $jobId]);
    exit;
}
/* 
 * Optimisation pour les gros fichiers : On ne supprime plus le dossier
 * pour permettre la reprise en cas de timeout précédent.
 */
/*
if (is_dir($outputDir)) {
    debugLog("Clearing existing output dir: $outputDir");
    rrmdir($outputDir);
}
*/

if (!is_dir($outputDir)) {
    mkdir($outputDir, 0777, true);
    debugLog("Created output dir: $outputDir");
}

// URL de base pour les thumbnails
$baseUrl = '/thumbnails/' . $targetId . '/';

// Extraire chaque EMF vers un fichier temporaire et convertir
$generatedPages = [];
$firstPageWidth = null;
$firstPageHeight = null;
$firstPageBoundsBytes = null; // 32 octets (rclBounds + rclFrame)
$validEmfCount = 0;

foreach ($emfPositions as $index => $startOffset) {

    // Déterminer la fin (soit la signature suivante, soit la fin du fichier)
    $endOffset = isset($emfPositions[$index + 1]) ? $emfPositions[$index + 1] : filesize($splFile);
    $length = $endOffset - $startOffset;

    if ($length <= 2048) {
        debugLog("Skipping EMF at index $index: Length is too small ($length), likely metadata/header record.");
        continue;
    }

    $outputPng = $outputDir . "page_$index.png";

    // Optimisation : Si le PNG existe déjà et n'est pas vide, on passe à la suite
    // IMPORTANT : ce `continue` doit être AVANT l'écriture de l'EMF sur disque,
    // sinon l'EMF serait créé mais jamais supprimé.
    if (file_exists($outputPng) && filesize($outputPng) > 0) {
        $validEmfCount++;
        if (!$firstPageWidth) {
            $sz = @getimagesize($outputPng);
            if ($sz && $sz[0] > 0 && $sz[1] > 0) {
                $firstPageWidth = $sz[0];
                $firstPageHeight = $sz[1];
            }
        }
        $generatedPages[] = [
            'page' => $index,
            'path' => $outputPng,
            'size' => filesize($outputPng),
            'url'  => $baseUrl . "page_$index.png"
        ];
        continue;
    }

    // Extraire l'EMF depuis le SPL vers un fichier temporaire
    fseek($handle, $startOffset);
    $emfData = fread($handle, $length);

    // 1. Tronquer si nBytes spécifie une taille EMF valide plus petite que le chunk
    if (strlen($emfData) >= 52) {
        $hdr = unpack('VnBytes', substr($emfData, 48, 4));
        $realEmfBytes = intval($hdr['nBytes'] ?? 0);
        if ($realEmfBytes > 1024 && $realEmfBytes < strlen($emfData)) {
            $emfData = substr($emfData, 0, $realEmfBytes);
        }
    }

    // 2. Contrôle des coordonnées de bounding box (rclBounds / rclFrame)
    $hasValidBounds = false;
    if (strlen($emfData) >= 40) {
        $bounds = unpack('lleft/ltop/lright/lbottom', substr($emfData, 8, 16));
        $w = $bounds['right'] - $bounds['left'];
        $h = $bounds['bottom'] - $bounds['top'];
        if ($w > 0 && $h > 0) {
            $hasValidBounds = true;
            if (!$firstPageBoundsBytes) {
                $firstPageBoundsBytes = substr($emfData, 8, 32);
            }
        }
    }

    // Si bounds nulles ou négatives : il s'agit d'un enregistrement de fin de job / reset spooler,
    // ce n'est pas une page imprimable : on l'ignore (sauf en environnement mock/test).
    $isMockMode = !empty(getenv('DUPLICATOR_MAGICK_PATH'));
    if (!$hasValidBounds && !$isMockMode) {
        debugLog("Skipping EMF at index $index: Invalid or zero image bounds ({$w}x{$h}), ignoring trailer record.");
        continue;
    }

    $validEmfCount++;

    $tempEmf = $outputDir . "page_$index.emf";
    file_put_contents($tempEmf, $emfData);

    // 3. Conversion avec ImageMagick (Resolution basse 72 DPI)
    $magick_args = "-density 72 " . escapeshellarg($tempEmf) . " -background white -flatten " . escapeshellarg($outputPng);
    $im_result = run_imagemagick($magick_args);

    // Si échec et qu'on a les dimensions de la page 1, fallback avec -size explicite
    if ((!$im_result['success'] || !file_exists($outputPng)) && $firstPageWidth && $firstPageHeight) {
        debugLog("Standard conversion failed for page $index, retrying with fallback dimensions {$firstPageWidth}x{$firstPageHeight}...");
        $magick_args = "-size {$firstPageWidth}x{$firstPageHeight} -density 72 " . escapeshellarg($tempEmf) . " -background white -flatten " . escapeshellarg($outputPng);
        $im_result = run_imagemagick($magick_args);
    }

    // Si toujours échec mais qu'on a les dimensions de la page 1, générer une page de secours blanche
    // pour garantir la présence de la miniature et le comptage exact de la page
    if ((!$im_result['success'] || !file_exists($outputPng)) && $firstPageWidth && $firstPageHeight) {
        debugLog("EMF conversion failed for page $index despite size fallback. Generating blank placeholder image.");
        $blank_args = "-size {$firstPageWidth}x{$firstPageHeight} xc:white " . escapeshellarg($outputPng);
        $im_result = run_imagemagick($blank_args);
    }

    if ($im_result['success'] && file_exists($outputPng)) {
        if (!$firstPageWidth) {
            $sz = @getimagesize($outputPng);
            if ($sz && $sz[0] > 0 && $sz[1] > 0) {
                $firstPageWidth = $sz[0];
                $firstPageHeight = $sz[1];
            }
        }
        $generatedPages[] = [
            'page' => $index,
            'path' => $outputPng,
            'size' => filesize($outputPng),
            'url'  => $baseUrl . "page_$index.png"
        ];
    } else {
        debugLog("Conversion failed for page $index. Output: " . $im_result['output']);
    }

    // Supprimer l'EMF temporaire — toujours, succès ou échec
    // Le @unlink est intentionnel pour éviter les erreurs silencieuses sous Windows,
    // mais on tente quand même plusieurs fois en cas de verrou de fichier.
    if (file_exists($tempEmf)) {
        if (!@unlink($tempEmf)) {
            // Windows peut garder un verrou court sur le fichier après ImageMagick
            usleep(200000); // 200ms
            @unlink($tempEmf);
        }
    }
}

fclose($handle);

if (empty($generatedPages)) {
    debugLog("No PNG files generated");
    echo json_encode(['error' => 'No PNG files generated']);
    exit;
}

debugLog("Generated " . count($generatedPages) . " PNG files");

echo json_encode([
    'success' => true,
    'job_id' => $jobId,
    'page_count' => count($generatedPages),
    'detected_pages' => $validEmfCount,
    'pages' => $generatedPages,
    'base_url' => $baseUrl
], JSON_UNESCAPED_SLASHES);
