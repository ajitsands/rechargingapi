<?php
/**
 * Application Packaging Script for Recharge API Mediator
 * Bundles all necessary source code files into a single deployable rechargingapi.zip file.
 */
header('Content-Type: text/plain; charset=utf-8');

$zipFile = 'rechargingapi.zip';

// Delete existing zip file if it already exists to prevent duplication
if (file_exists($zipFile)) {
    unlink($zipFile);
}

if (!class_exists('ZipArchive')) {
    die("Error: PHP ZipArchive extension is not enabled on this environment. Cannot package files.\n");
}

$zip = new ZipArchive();
if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    die("Error: Cannot open/create <$zipFile>\n");
}

// Create recursive directory iterator
$dirIterator = new RecursiveDirectoryIterator(__DIR__, RecursiveDirectoryIterator::SKIP_DOTS);
$files = new RecursiveIteratorIterator($dirIterator, RecursiveIteratorIterator::LEAVES_ONLY);

$excludedDirs = ['.git', 'uploads', 'temp', 'brain'];
$excludedFiles = [$zipFile, 'package.php', 'APi Application.zip'];

$addedCount = 0;

echo "Packaging Recharge API Mediator...\n";
echo "====================================\n";

foreach ($files as $name => $file) {
    if (!$file->isDir()) {
        $filePath = $file->getRealPath();
        $relativePath = substr($filePath, strlen(__DIR__) + 1);
        
        // Check if inside excluded directory
        $exclude = false;
        foreach ($excludedDirs as $dir) {
            if (strpos($relativePath, $dir . DIRECTORY_SEPARATOR) === 0 || strpos($relativePath, $dir . '/') === 0) {
                $exclude = true;
                break;
            }
        }
        
        // Check if excluded file name
        if (in_array($relativePath, $excludedFiles)) {
            $exclude = true;
        }
        
        if (!$exclude) {
            // Standardize path separators to forward slash for ZIP cross-platform compatibility
            $zipPath = str_replace('\\', '/', $relativePath);
            $zip->addFile($filePath, $zipPath);
            echo "Added: $zipPath\n";
            $addedCount++;
        }
    }
}

$zip->close();
echo "====================================\n";
echo "Success! Package created successfully:\n";
echo "File Name: $zipFile\n";
echo "Total Files Packaged: $addedCount\n";
echo "Instructions: Upload $zipFile to your production server, extract it, and access install.php in your web browser to complete setup!\n";
?>
