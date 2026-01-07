<?php

header ('Content-Type: application/json; charset=utf-8');
// (Opsional saat uji coba lintas-origin)
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* ====== KONFIGURASI DB & TOKEN ====== */
$DB_HOST = '127.0.0.1';
$DB_PORT = 3306;
$DB_USER = 'root';
$DB_PASS = '';              // default XAMPP
$DB_NAME = 'kampus';
$TOKEN   = 'TOKEN-STATIC-12345'; // ganti sesuai kebutuhan

/* ====== KONEKSI ====== */
$mysqli = @new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME, $DB_PORT);
if ($mysqli->connect_errno) {
  respond(['status'=>'error','message'=>'Gagal koneksi DB','detail'=>$mysqli->connect_error], 500);
}

/* ====== UTIL SEDERHANA ====== */
function respond($data, int $code=200){ http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function get_json_body(){
  $raw = file_get_contents('php://input');
  $data = json_decode($raw, true);
  return is_array($data) ? $data : [];
}

function get_authorization_header(){
  // Ambil semua header
  if (function_exists('apache_request_headers')) {
    $headers = apache_request_headers();
    // Normalisasi nama header
    $headers = array_change_key_case($headers, CASE_LOWER);
    return $headers['authorization'] ?? '';
  }
  // fallback
  return $_SERVER['HTTP_AUTHORIZATION'] ?? '';
}

function require_token($token_expected){
  //$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
  $auth = get_authorization_header();
  // Format: "Bearer xxx"
  if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) respond(['status'=>'error','message'=>'Unauthorized (token kosong)'], 401);
  if (trim($m[1]) !== $token_expected) respond(['status'=>'error','message'=>'Unauthorized (token salah)'], 401);
}

/* ====== ROUTING SEDERHANA (pakai query string) ======
   action:
    - list   : GET   /?action=list&search=&page=&limit=
    - show   : GET   /?action=show&id=1
    - create : POST  /?action=create
    - update : PUT   /?action=update&id=1
    - delete : DELETE/?action=delete&id=1
===================================================== */
$action = $_GET['action'] ?? 'list';

/* ====== HANDLER ====== */
switch ($_SERVER['REQUEST_METHOD']) {
  case 'GET':
    if ($action === 'list') handle_list($mysqli);
    if ($action === 'show') handle_show($mysqli);
    respond(['status'=>'error','message'=>'Endpoint GET tidak ditemukan'], 404);
  case 'POST':
    if ($action === 'create') { require_token($TOKEN); handle_create($mysqli); }
    respond(['status'=>'error','message'=>'Endpoint POST tidak ditemukan'], 404);
  case 'PUT':
    if ($action === 'update') { require_token($TOKEN); handle_update($mysqli); }
    respond(['status'=>'error','message'=>'Endpoint PUT tidak ditemukan'], 404);
  case 'DELETE':
    if ($action === 'delete') { require_token($TOKEN); handle_delete($mysqli); }
    respond(['status'=>'error','message'=>'Endpoint DELETE tidak ditemukan'], 404);
  default:
    respond(['status'=>'error','message'=>'Metode tidak didukung'], 405);
}

/* ====== FUNGSI CRUD ====== */

// LIST: ?action=list&search=&page=1&limit=10
function handle_list(mysqli $db){
  $search = $db->real_escape_string($_GET['search'] ?? '');
  $page   = max(1, (int)($_GET['page'] ?? 1));
  $limit  = min(100, max(1, (int)($_GET['limit'] ?? 10)));
  $offset = ($page - 1) * $limit;

  $where = '';
if ($search !== '') {
    $q = "%$search%";
    $where = "WHERE nim LIKE '{$db->real_escape_string($q)}' OR nama LIKE '{$db->real_escape_string($q)}' OR prodi LIKE '{$db->real_escape_string($q)}'";
  }

  $sql  = "SELECT id,nim,nama,prodi,angkatan,created_at FROM mahasiswa $where ORDER BY id DESC LIMIT $limit OFFSET $offset";
  $rows = [];
  if ($res = $db->query($sql)) {
    while($r = $res->fetch_assoc()) $rows[] = $r;
    $res->free();
  } else {
    respond(['status'=>'error','message'=>'Query gagal (list)','detail'=>$db->error], 500);
  }

  $count = 0;
  $sqlc = "SELECT COUNT(*) AS total FROM mahasiswa ".($where ?: '');
  if ($resc = $db->query($sqlc)) { $count = (int)$resc->fetch_assoc()['total']; $resc->free(); }

  respond(['status'=>'ok','data'=>$rows,'pagination'=>['page'=>$page,'limit'=>$limit,'total'=>$count]]);
}

// SHOW: ?action=show&id=1
function handle_show(mysqli $db){
  $id = (int)($_GET['id'] ?? 0);
  if ($id <= 0) respond(['status'=>'error','message'=>'ID tidak valid'], 422);

  $sql = "SELECT id,nim,nama,prodi,angkatan,created_at FROM mahasiswa WHERE id=$id";
  if ($res = $db->query($sql)) {
    $row = $res->fetch_assoc();
    $res->free();
    if (!$row) respond(['status'=>'error','message'=>'Data tidak ditemukan'], 404);
    respond(['status'=>'ok','data'=>$row]);
  } else {
    respond(['status'=>'error','message'=>'Query gagal (show)','detail'=>$db->error], 500);
  }
}

// CREATE: POST ?action=create  (JSON: nim,nama,prodi,angkatan)
function handle_create(mysqli $db){
  $p = get_json_body();
  foreach (['nim','nama','prodi','angkatan'] as $f) {
    if (!isset($p[$f]) || $p[$f]==='') respond(['status'=>'error','message'=>"Field '$f' wajib"], 422);
  }
  if (!preg_match('/^\d{4}$/', (string)$p['angkatan'])) respond(['status'=>'error','message'=>'Angkatan harus tahun (YYYY)'], 422);

  $nim = $db->real_escape_string(trim($p['nim']));
  $nama = $db->real_escape_string(trim($p['nama']));
  $prodi = $db->real_escape_string(trim($p['prodi']));
  $angkatan = (int)$p['angkatan'];

  $sql = "INSERT INTO mahasiswa (nim,nama,prodi,angkatan) VALUES ('$nim','$nama','$prodi',$angkatan)";
  if ($db->query($sql)) {
    $_GET['id'] = $db->insert_id; // reuse show()
    handle_show($db);
  } else {
    if ($db->errno == 1062) respond(['status'=>'error','message'=>'NIM sudah terdaftar'], 409);
    respond(['status'=>'error','message'=>'Gagal menambah','detail'=>$db->error], 500);
  }
}

// UPDATE: PUT ?action=update&id=1  (JSON: nim/nama/prodi/angkatan)
function handle_update(mysqli $db){
  $id = (int)($_GET['id'] ?? 0);
  if ($id <= 0) respond(['status'=>'error','message'=>'ID tidak valid'], 422);

  // cek ada datanya
  $cek = $db->query("SELECT id FROM mahasiswa WHERE id=$id");
  if (!$cek || $cek->num_rows === 0) respond(['status'=>'error','message'=>'Data tidak ditemukan'], 404);

  $p = get_json_body();
  $set = [];
  if (isset($p['nim']))      $set[] = "nim='". $db->real_escape_string(trim((string)$p['nim'])) ."'";
  if (isset($p['nama']))     $set[] = "nama='". $db->real_escape_string(trim((string)$p['nama'])) ."'";
  if (isset($p['prodi']))    $set[] = "prodi='". $db->real_escape_string(trim((string)$p['prodi'])) ."'";
  if (isset($p['angkatan'])) {
    if (!preg_match('/^\d{4}$/', (string)$p['angkatan'])) respond(['status'=>'error','message'=>'Angkatan harus tahun (YYYY)'], 422);
    $set[] = "angkatan=".(int)$p['angkatan'];
  }
  if (!$set) respond(['status'=>'error','message'=>'Tidak ada field untuk diupdate'], 422);

  $sql = "UPDATE mahasiswa SET ".implode(',', $set)." WHERE id=$id";
  if ($db->query($sql)) {
    $_GET['id'] = $id; // reuse show()
    handle_show($db);
  } else {
    if ($db->errno == 1062) respond(['status'=>'error','message'=>'NIM sudah terdaftar'], 409);
    respond(['status'=>'error','message'=>'Gagal update','detail'=>$db->error], 500);
  }
}

// DELETE: DELETE ?action=delete&id=1
function handle_delete(mysqli $db){
  $id = (int)($_GET['id'] ?? 0);
  if ($id <= 0) respond(['status'=>'error','message'=>'ID tidak valid'], 422);

  // cek ada datanya
  $cek = $db->query("SELECT id FROM mahasiswa WHERE id=$id");
  if (!$cek || $cek->num_rows === 0) respond(['status'=>'error','message'=>'Data tidak ditemukan'], 404);

  if ($db->query("DELETE FROM mahasiswa WHERE id=$id")) {
    respond(['status'=>'ok','message'=>'Berhasil menghapus']);
  } else {
    respond(['status'=>'error','message'=>'Gagal menghapus','detail'=>$db->error], 500);
  }
}
