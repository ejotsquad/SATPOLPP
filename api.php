<?php
// --- HEADER ANTI-CACHE & CORS (PENTING AGAR DATA SELALU BARU) ---
// Baris-baris ini memberitahu browser untuk tidak menyimpan (cache) respon API ini
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header("Expires: Mon, 26 Jul 1997 05:00:00 GMT"); // Tanggal kadaluarsa di masa lalu

// Header standar untuk akses
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=UTF-8");

// --- KONFIGURASI DATABASE ---
$host = 'localhost';
$db_name = 'ejots557_satpolpp';
$username = 'ejots557_febribionille';
$password = 'anakbajenk';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    http_response_code(500);
    echo json_encode(["error" => "Koneksi Database Gagal: " . $e->getMessage()]);
    exit();
}

// --- LOGIKA UTAMA ---
$method = $_SERVER['REQUEST_METHOD'];
$uploadDir = 'uploads/';

// Buat folder uploads jika belum ada
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// 1. GET: Ambil semua data koleksi dan filenya
if ($method === 'GET') {
    try {
        $stmt = $pdo->query("SELECT * FROM collections ORDER BY created_at DESC");
        $collections = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($collections as $col) {
            // Ambil file untuk setiap koleksi
            $stmtFiles = $pdo->prepare("SELECT * FROM files WHERE collection_id = ?");
            $stmtFiles->execute([$col['id']]);
            $filesData = $stmtFiles->fetchAll(PDO::FETCH_ASSOC);

            // Format ulang agar sesuai dengan struktur JavaScript di HTML
            $formattedFiles = array_map(function($f) {
                return [
                    'id' => $f['id'], // ID Database file
                    'realName' => $f['real_name'],
                    'url' => $f['file_path'], // URL fisik
                    'type' => $f['file_type'],
                    'size' => $f['file_size']
                ];
            }, $filesData);

            $result[] = [
                'id' => $col['id'], // ID Database koleksi
                'title' => $col['title'],
                'label' => $col['label'],
                'uploader' => $col['uploader'],
                'totalSize' => $col['total_size'],
                'date' => date('d M Y, H:i', strtotime($col['created_at'])),
                'files' => $formattedFiles
            ];
        }

        echo json_encode($result);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["error" => $e->getMessage()]);
    }
}

// 2. POST: Upload data baru
elseif ($method === 'POST') {
    try {
        $pdo->beginTransaction();

        // Ambil data text
        $title = $_POST['title'] ?? 'Tanpa Judul';
        $label = $_POST['label'] ?? 'Umum';
        $uploader = $_POST['uploader'] ?? 'Anonim';
        $totalSize = $_POST['totalSize'] ?? '0 KB';

        // Insert ke tabel collections
        $stmt = $pdo->prepare("INSERT INTO collections (title, label, uploader, total_size) VALUES (?, ?, ?, ?)");
        $stmt->execute([$title, $label, $uploader, $totalSize]);
        $collectionId = $pdo->lastInsertId();

        // Proses File Upload
        if (!empty($_FILES['files'])) {
            // Normalisasi array files
            $files = $_FILES['files'];
            $count = is_array($files['name']) ? count($files['name']) : 0;
            
            for ($i = 0; $i < $count; $i++) {
                $fileName = $files['name'][$i];
                $fileTmpName = $files['tmp_name'][$i];
                $fileType = $files['type'][$i];
                $fileSizeRaw = $files['size'][$i];
                $fileSize = formatBytes($fileSizeRaw);
                
                // Buat nama unik agar tidak tertimpa
                $serverName = uniqid() . '_' . basename($fileName);
                $targetPath = $uploadDir . $serverName;

                if (move_uploaded_file($fileTmpName, $targetPath)) {
                    // Insert ke tabel files
                    $stmtFile = $pdo->prepare("INSERT INTO files (collection_id, real_name, server_name, file_type, file_size, file_path) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmtFile->execute([$collectionId, $fileName, $serverName, $fileType, $fileSize, $targetPath]);
                }
            }
        }

        $pdo->commit();
        echo json_encode(["status" => "success", "message" => "Berhasil diupload"]);

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(["error" => "Gagal Upload: " . $e->getMessage()]);
    }
}

// 3. DELETE: Hapus data
elseif ($method === 'DELETE') {
    // Membaca input JSON (karena biasanya DELETE mengirim raw body)
    $input = json_decode(file_get_contents("php://input"), true);
    $id = $input['id'] ?? null;

    if ($id) {
        try {
            // 1. Ambil info file fisik dulu untuk dihapus dari server
            $stmt = $pdo->prepare("SELECT file_path FROM files WHERE collection_id = ?");
            $stmt->execute([$id]);
            $files = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 2. Hapus file fisik
            foreach ($files as $f) {
                if (file_exists($f['file_path'])) {
                    unlink($f['file_path']);
                }
            }

            // 3. Hapus data dari database
            $stmtDel = $pdo->prepare("DELETE FROM collections WHERE id = ?");
            $stmtDel->execute([$id]);

            echo json_encode(["status" => "success", "message" => "Data dihapus"]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["error" => $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["error" => "ID tidak ditemukan"]);
    }
}

// Fungsi helper untuk format ukuran (sama dengan JS)
function formatBytes($bytes, $precision = 2) { 
    $units = array('B', 'KB', 'MB', 'GB', 'TB'); 
    $bytes = max($bytes, 0); 
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024)); 
    $pow = min($pow, count($units) - 1); 
    $bytes /= pow(1024, $pow); 
    return round($bytes, $precision) . ' ' . $units[$pow]; 
}
?>