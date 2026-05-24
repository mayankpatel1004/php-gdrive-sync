<?php
/**
 * Sync a local folder to a personal Google Drive account.
 *
 * Required: credentials.json (OAuth 2.0 Desktop client)
 *           vendor/autoload.php (from composer require google/apiclient)
 *           token.json (will be created automatically on first run)
 *           sync_map.json (will be created automatically)
 */

require_once __DIR__ . '/vendor/autoload.php';

// -------------------------------------------------------------------
// CONFIGURATION – CHANGE THESE
// -------------------------------------------------------------------
define('LOCAL_SYNC_DIR', '/home/mayankpatel104/Pictures/Screenshots');   // Absolute path to the folder you want to sync
define('GOOGLE_DRIVE_FOLDER_ID', '1xrjBO6gxJmDGfJ1eAxpBL0p1OfdWqEky'); // ID of the Google Drive folder (see notes)
define('DELETE_REMOVED_FILES', true);  // Set to false if you never want to delete files from Drive

// File where we store OAuth tokens and the sync mapping
define('TOKEN_FILE', __DIR__ . '/token.json');
define('MAP_FILE', __DIR__ . '/sync_map.json');
define('CREDENTIALS_FILE', __DIR__ . '/credentials.json');

// -------------------------------------------------------------------
// No changes needed below this line
// -------------------------------------------------------------------

/**
 * Set up the Google Client and authenticate.
 */
function getClient(): Google\Client
{
    $client = new Google\Client();
    $client->setApplicationName('Personal Drive Sync');
    $client->setScopes(Google_Service_Drive::DRIVE_FILE);
    $client->setAuthConfig(CREDENTIALS_FILE);
    $client->setAccessType('offline');
    $client->setPrompt('select_account consent');

    // Load existing token if available
    if (file_exists(TOKEN_FILE)) {
        $accessToken = json_decode(file_get_contents(TOKEN_FILE), true);
        $client->setAccessToken($accessToken);
    }

    // If no valid token, get a new one via OAuth browser flow
    if ($client->isAccessTokenExpired()) {
        if ($client->getRefreshToken()) {
            $client->fetchAccessTokenWithRefreshToken($client->getRefreshToken());
        } else {
            // Request a new token – this will print a URL to visit
            printf("Open this URL in your browser:\n%s\n", $client->createAuthUrl());
            print "Enter the verification code: ";
            $authCode = trim(fgets(STDIN));

            $accessToken = $client->fetchAccessTokenWithAuthCode($authCode);
            $client->setAccessToken($accessToken);

            // Save the token (including refresh token) for future runs
            if (!file_exists(dirname(TOKEN_FILE))) {
                mkdir(dirname(TOKEN_FILE), 0700, true);
            }
            file_put_contents(TOKEN_FILE, json_encode($client->getAccessToken()));
        }
    }

    return $client;
}

/**
 * Load or initialise the mapping file.
 * Structure: [ 'relative/path' => [ 'drive_id' => '...', 'hash' => '...', 'mtime' => ... ] ]
 */
function loadSyncMap(): array
{
    if (file_exists(MAP_FILE)) {
        return json_decode(file_get_contents(MAP_FILE), true) ?: [];
    }
    return [];
}

function saveSyncMap(array $map): void
{
    file_put_contents(MAP_FILE, json_encode($map, JSON_PRETTY_PRINT));
}

/**
 * Recursively scan a directory and return an array of files with relative paths.
 */
function scanLocalFiles(string $baseDir): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $relativePath = str_replace('\\', '/', substr($file->getPathname(), strlen($baseDir) + 1));
            $files[$relativePath] = [
                'full_path' => $file->getPathname(),
                'mtime'     => $file->getMTime(),
            ];
        }
    }
    return $files;
}

/**
 * Main sync logic.
 */
function syncFolder(Google_Service_Drive $driveService, string $localDir, string $driveFolderId, bool $deleteRemoved): void
{
    $map = loadSyncMap();
    $localFiles = scanLocalFiles($localDir);

    // Find files that need to be uploaded or updated
    foreach ($localFiles as $relativePath => $info) {
        $fullPath = $info['full_path'];
        $currentHash = md5_file($fullPath);
        if ($currentHash === false) {
            echo "Warning: Cannot read file $fullPath\n";
            continue;
        }

        $existing = $map[$relativePath] ?? null;

        // File is new or hash changed => upload/update
        if (!$existing || $existing['hash'] !== $currentHash) {
            printf("%s file: %s\n", $existing ? 'Updating' : 'Uploading', $relativePath);

            try {
                $driveId = uploadOrUpdateFile($driveService, $fullPath, $relativePath, $driveFolderId, $existing['drive_id'] ?? null);
                $map[$relativePath] = [
                    'drive_id' => $driveId,
                    'hash'     => $currentHash,
                    'mtime'    => $info['mtime'],
                ];
            } catch (Exception $e) {
                echo "Error processing $relativePath: " . $e->getMessage() . "\n";
            }
        }
    }

    // Optionally delete files from Drive that no longer exist locally
    if ($deleteRemoved) {
        $removed = array_diff(array_keys($map), array_keys($localFiles));
        foreach ($removed as $relativePath) {
            $driveId = $map[$relativePath]['drive_id'];
            printf("Deleting removed file: %s\n", $relativePath);
            try {
                $driveService->files->delete($driveId);
                unset($map[$relativePath]);
            } catch (Exception $e) {
                echo "Error deleting $relativePath: " . $e->getMessage() . "\n";
            }
        }
    }

    saveSyncMap($map);
    echo "Sync completed.\n";
}

/**
 * Upload a new file or update an existing one.
 * Returns the Drive file ID.
 */
function uploadOrUpdateFile(Google_Service_Drive $driveService, string $localPath, string $relativePath, string $parentFolderId, ?string $existingDriveId): string
{
    $fileMetadata = new Google_Service_Drive_DriveFile([
        'name'    => basename($relativePath),
        'parents' => [$parentFolderId],
    ]);

    $mimeType = mime_content_type($localPath) ?: 'application/octet-stream';
    $content = file_get_contents($localPath);

    if ($existingDriveId) {
        // Update existing file (new revision)
        $updatedFile = $driveService->files->update($existingDriveId, $fileMetadata, [
            'data'       => $content,
            'mimeType'   => $mimeType,
            'uploadType' => 'multipart',
        ]);
        return $updatedFile->id;
    } else {
        // Create new file
        $createdFile = $driveService->files->create($fileMetadata, [
            'data'       => $content,
            'mimeType'   => $mimeType,
            'uploadType' => 'multipart',
        ]);
        return $createdFile->id;
    }
}

// -------------------------------------------------------------------
// Run the script
// -------------------------------------------------------------------

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

if (!file_exists(CREDENTIALS_FILE)) {
    die("Missing credentials.json. Download it from Google Cloud Console.\n");
}

if (!is_dir(LOCAL_SYNC_DIR)) {
    die("Local sync directory does not exist: " . LOCAL_SYNC_DIR . "\n");
}

$client = getClient();
$driveService = new Google_Service_Drive($client);

syncFolder($driveService, LOCAL_SYNC_DIR, GOOGLE_DRIVE_FOLDER_ID, DELETE_REMOVED_FILES);