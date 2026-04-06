<?php
require_once __DIR__ . '/vendor/autoload.php';
use Smalot\PdfParser\Parser;

// ── Setup ──
$uploadDir = __DIR__ . '/uploads';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
    file_put_contents($uploadDir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\.php$\">\nDeny from all\n</FilesMatch>\n");
}
// Cleanup files older than 1 hour
foreach (glob($uploadDir . '/*.pdf') as $f) {
    if (filemtime($f) < time() - 3600) @unlink($f);
}

// ── AJAX API ──
$ct = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
if (strpos($ct, 'application/json') !== false) {
    header('Content-Type: application/json; charset=utf-8');
    $input = json_decode(file_get_contents('php://input'), true);
    $action = isset($input['action']) ? $input['action'] : '';
    $file = isset($input['file']) ? basename($input['file']) : '';
    $filePath = $uploadDir . '/' . $file;

    if (!$file || !preg_match('/^[a-f0-9]+\.pdf$/', $file) || !file_exists($filePath)) {
        echo json_encode(['error' => 'Invalid file']);
        exit;
    }
    try {
        $parser = new Parser();
        $pdf = $parser->parseFile($filePath);
        $pages = $pdf->getPages();
    } catch (Exception $e) {
        echo json_encode(['error' => 'Parse error: ' . $e->getMessage()]);
        exit;
    } catch (Error $e) {
        echo json_encode(['error' => 'Fatal: ' . $e->getMessage()]);
        exit;
    }

    $jsonFlags = JSON_INVALID_UTF8_SUBSTITUTE;

    if ($action === 'extract') {
        try {
            $selections = isset($input['selections']) ? $input['selections'] : [];
            $tables = [];
            foreach ($selections as $sel) {
                $pageIdx = (int)$sel['page'] - 1;
                if ($pageIdx < 0 || !isset($pages[$pageIdx])) continue;
                $rect = [
                    'x1' => min((float)$sel['x1'], (float)$sel['x2']),
                    'y1' => min((float)$sel['y1'], (float)$sel['y2']),
                    'x2' => max((float)$sel['x1'], (float)$sel['x2']),
                    'y2' => max((float)$sel['y1'], (float)$sel['y2']),
                ];
                $extracted = extractTablesFromRedBoxes($pages[$pageIdx], [$rect]);
                $tables[] = [
                    'page'  => (int)$sel['page'],
                    'selId' => isset($sel['id']) ? (int)$sel['id'] : 0,
                    'table' => !empty($extracted) ? $extracted[0] : null,
                ];
            }
            echo json_encode(['tables' => $tables], $jsonFlags);
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        } catch (Error $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'auto_detect') {
        try {
            $redRects = findRedAnnotations($pdf);
            $allTables = [];
            foreach ($pages as $pi => $page) {
                $tables = [];
                if (!empty($redRects)) {
                    $tables = extractTablesFromRedBoxes($page, $redRects);
                }
                if (empty($tables)) {
                    $tables = detectTablesPositional($page);
                }
                if (empty($tables)) {
                    $text = $page->getText();
                    $tables = detectTablesFromText($text);
                }
                foreach ($tables as $t) {
                    $t['page'] = $pi + 1;
                    $allTables[] = $t;
                }
            }
            echo json_encode(['tables' => $allTables, 'redRects' => $redRects], $jsonFlags);
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        } catch (Error $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }

    echo json_encode(['error' => 'Unknown action']);
    exit;
}

// ── File Upload ──
$uploadError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['pdf_file'])) {
    if ($_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) {
        $uploadError = 'Upload failed.';
    } else {
        $ext = strtolower(pathinfo($_FILES['pdf_file']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            $uploadError = 'Only PDF files are allowed.';
        } elseif ($_FILES['pdf_file']['size'] > 20 * 1024 * 1024) {
            $uploadError = 'File too large (max 20MB).';
        } else {
            $savedName = bin2hex(random_bytes(16)) . '.pdf';
            move_uploaded_file($_FILES['pdf_file']['tmp_name'], $uploadDir . '/' . $savedName);
            header('Location: ?file=' . urlencode($savedName) . '&name=' . urlencode($_FILES['pdf_file']['name']));
            exit;
        }
    }
}

// ── Page State ──
$previewFile = isset($_GET['file']) ? basename($_GET['file']) : '';
$originalName = isset($_GET['name']) ? $_GET['name'] : $previewFile;
$isPreview = !empty($previewFile) && preg_match('/^[a-f0-9]+\.pdf$/', $previewFile) && file_exists($uploadDir . '/' . $previewFile);

// ══════════════════════════════════════════
// Helper Functions
// ══════════════════════════════════════════

function cleanPdfText($raw)
{
    $clean = str_replace("\x00", '', $raw);
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $clean);
    // Remove non-ASCII high bytes (garbled text like ��c�Vh]�xn��)
    $clean = preg_replace('/[\x80-\xFF]+/', '', $clean);
    $clean = trim($clean);
    if (strlen($clean) < 2) return $clean;
    $evenCount = 0; $twoCount = 0;
    for ($i = 0; $i < strlen($clean); $i += 2) {
        $evenCount++;
        if ($clean[$i] === '2') $twoCount++;
    }
    if ($evenCount >= 1 && $twoCount === $evenCount) {
        $decoded = '';
        for ($i = 1; $i < strlen($clean); $i += 2) {
            $decoded .= $clean[$i];
        }
        return trim($decoded);
    }
    return $clean;
}

function findRedAnnotations($pdf)
{
    $rects = [];
    foreach ($pdf->getObjects() as $id => $obj) {
        try { $d = $obj->getDetails(); } catch (Exception $e) { continue; } catch (Error $e) { continue; }
        $subtype = isset($d['Subtype']) ? $d['Subtype'] : '';
        if (!in_array($subtype, ['Ink', 'Square', 'Polygon', 'Circle', 'Polyline'])) continue;
        if (!isset($d['Rect'])) continue;
        $isRed = false;
        if (isset($d['C']) && is_array($d['C']) && count($d['C']) >= 3) {
            $c = $d['C'];
            if ($c[0] > 0.5 && $c[1] < 0.4 && $c[2] < 0.4) $isRed = true;
        }
        if (!$isRed) continue;
        $rect = $d['Rect'];
        $rects[] = [
            'x1' => min($rect[0], $rect[2]), 'y1' => min($rect[1], $rect[3]),
            'x2' => max($rect[0], $rect[2]), 'y2' => max($rect[1], $rect[3]),
        ];
    }
    return $rects;
}

function extractTablesFromRedBoxes($page, $redRects)
{
    $tables = [];
    try { $dataTm = $page->getDataTm(); if (empty($dataTm)) return []; } catch (Exception $e) { return []; }

    $allElements = [];
    foreach ($dataTm as $item) {
        $tm = $item[0]; $txt = cleanPdfText($item[1]);
        if ($txt === '' || mb_strlen($txt) > 200) continue;
        if (preg_match('/[\x80-\xFF]{3,}/', $txt)) continue;
        if (preg_match('/[^\x20-\x7E]{3,}/', $txt)) continue;
        $allElements[] = ['x' => (float)$tm[4], 'y' => (float)$tm[5], 'text' => $txt];
    }

    foreach ($redRects as $rect) {
        $pad = 5;
        $inside = [];
        foreach ($allElements as $el) {
            if ($el['x'] >= $rect['x1'] - $pad && $el['x'] <= $rect['x2'] + $pad &&
                $el['y'] >= $rect['y1'] - $pad && $el['y'] <= $rect['y2'] + $pad) {
                $inside[] = $el;
            }
        }
        if (count($inside) < 3) continue;

        usort($inside, function ($a, $b) {
            $dy = $b['y'] - $a['y'];
            if (abs($dy) > 3) return $dy > 0 ? 1 : -1;
            return $a['x'] - $b['x'] > 0 ? 1 : -1;
        });

        $rows = []; $currentY = null; $currentRow = [];
        foreach ($inside as $el) {
            if ($currentY === null || abs($el['y'] - $currentY) > 5) {
                if (!empty($currentRow)) { usort($currentRow, function ($a, $b) { return $a['x'] - $b['x'] > 0 ? 1 : -1; }); $rows[] = $currentRow; }
                $currentRow = [$el]; $currentY = $el['y'];
            } else { $currentRow[] = $el; }
        }
        if (!empty($currentRow)) { usort($currentRow, function ($a, $b) { return $a['x'] - $b['x'] > 0 ? 1 : -1; }); $rows[] = $currentRow; }

        $titleLines = []; $dataRows = [];
        foreach ($rows as $row) {
            $cellTexts = array_map(function ($c) { return $c['text']; }, $row);
            if (count($row) >= 3) { $dataRows[] = $cellTexts; }
            else {
                $combined = implode(' ', $cellTexts);
                if (!empty($dataRows)) { $dataRows[] = $cellTexts; }
                else { $titleLines[] = $combined; }
            }
        }

        $title = implode("\n", $titleLines);
        if (count($dataRows) >= 2) {
            $table = formatTable($dataRows);
            $table['title'] = $title;
            $tables[] = $table;
        } elseif (!empty($titleLines) || !empty($dataRows)) {
            $allRows = array_map(function ($row) { return array_map(function ($c) { return $c['text']; }, $row); }, $rows);
            if (count($allRows) >= 2) {
                $table = formatTable($allRows);
                $table['title'] = '';
                $tables[] = $table;
            }
        }
    }
    return $tables;
}

function detectTablesPositional($page)
{
    $tables = [];
    try {
        $dataTm = $page->getDataTm();
        if (empty($dataTm)) return [];
        $elements = [];
        foreach ($dataTm as $item) {
            $tm = $item[0]; $txt = cleanPdfText($item[1]);
            if ($txt === '') continue;
            if (preg_match('/[\x80-\xFF]{3,}/', $txt)) continue;
            $elements[] = ['x' => round((float)$tm[4], 1), 'y' => round((float)$tm[5], 1), 'text' => $txt];
        }
        if (empty($elements)) return [];
        usort($elements, function ($a, $b) { $dy = $b['y'] - $a['y']; if (abs($dy) > 1) return $dy > 0 ? 1 : -1; return $a['x'] - $b['x'] > 0 ? 1 : -1; });
        $rows = []; $currentY = null; $currentRow = [];
        foreach ($elements as $el) {
            if ($currentY === null || abs($el['y'] - $currentY) > 3) {
                if (!empty($currentRow)) { usort($currentRow, function ($a, $b) { return $a['x'] - $b['x'] > 0 ? 1 : -1; }); $rows[] = $currentRow; }
                $currentRow = [$el]; $currentY = $el['y'];
            } else { $currentRow[] = $el; }
        }
        if (!empty($currentRow)) { usort($currentRow, function ($a, $b) { return $a['x'] - $b['x'] > 0 ? 1 : -1; }); $rows[] = $currentRow; }
        $tableRows = []; $prevCount = 0;
        foreach ($rows as $row) {
            $colCount = count($row);
            if ($colCount >= 3) {
                if ($prevCount === 0 || abs($colCount - $prevCount) <= 2) {
                    $tableRows[] = array_map(function ($c) { return $c['text']; }, $row);
                    $prevCount = $colCount;
                } else {
                    if (count($tableRows) >= 2) $tables[] = formatTable($tableRows);
                    $tableRows = [array_map(function ($c) { return $c['text']; }, $row)];
                    $prevCount = $colCount;
                }
            } else {
                if (count($tableRows) >= 2) $tables[] = formatTable($tableRows);
                $tableRows = []; $prevCount = 0;
            }
        }
        if (count($tableRows) >= 2) $tables[] = formatTable($tableRows);
    } catch (Exception $e) {}
    return $tables;
}

function detectTablesFromText($text)
{
    $allTables = [];
    $strategies = ['/\s{2,}|\t+/', '/\t+/', '/\s*\|\s*/', '/\s*;\s*/'];
    foreach ($strategies as $pattern) {
        $tables = detectWithPattern($text, $pattern);
        if (!empty($tables)) $allTables = array_merge($allTables, $tables);
    }
    if (empty($allTables)) $allTables = detectWithSingleSpace($text);
    return $allTables;
}

function detectWithPattern($text, $pattern)
{
    $lines = explode("\n", $text); $tables = []; $currentTable = []; $prevColCount = 0;
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (empty($trimmed)) {
            if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
            $currentTable = []; $prevColCount = 0; continue;
        }
        $cols = preg_split($pattern, $trimmed);
        $cols = array_values(array_filter($cols, function ($c) { return trim($c) !== ''; }));
        $colCount = count($cols);
        if ($colCount >= 2) {
            if ($prevColCount === 0 || abs($colCount - $prevColCount) <= 2) {
                $currentTable[] = $cols; $prevColCount = $colCount;
            } else {
                if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
                $currentTable = [$cols]; $prevColCount = $colCount;
            }
        } else {
            if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
            $currentTable = []; $prevColCount = 0;
        }
    }
    if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
    return $tables;
}

function detectWithSingleSpace($text)
{
    $lines = explode("\n", $text); $tables = []; $currentTable = []; $prevColCount = 0;
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (empty($trimmed)) {
            if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
            $currentTable = []; $prevColCount = 0; continue;
        }
        $cols = preg_split('/\s+/', $trimmed); $colCount = count($cols);
        if ($colCount >= 3) {
            if ($prevColCount === 0 || $colCount === $prevColCount) {
                $currentTable[] = $cols; $prevColCount = $colCount;
            } else {
                if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
                $currentTable = [$cols]; $prevColCount = $colCount;
            }
        } else {
            if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
            $currentTable = []; $prevColCount = 0;
        }
    }
    if (count($currentTable) >= 2) $tables[] = formatTable($currentTable);
    return $tables;
}

function formatTable($rows)
{
    $maxCols = 0;
    foreach ($rows as $row) $maxCols = max($maxCols, count($row));
    foreach ($rows as &$row) { while (count($row) < $maxCols) $row[] = ''; } unset($row);
    $widths = array_fill(0, $maxCols, 0);
    foreach ($rows as $row) { foreach ($row as $c => $cell) { $len = mb_strlen(trim($cell)); if ($len > $widths[$c]) $widths[$c] = $len; } }
    $formatted = []; $sep = '+';
    foreach ($widths as $w) $sep .= str_repeat('-', $w + 2) . '+';
    $formatted[] = $sep;
    foreach ($rows as $ri => $row) {
        $line = '|';
        foreach ($row as $c => $cell) $line .= ' ' . str_pad(trim($cell), $widths[$c]) . ' |';
        $formatted[] = $line;
        if ($ri === 0) $formatted[] = $sep;
    }
    $formatted[] = $sep;
    return ['text' => implode("\n", $formatted), 'rows' => count($rows), 'columns' => $maxCols];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PDF Table Extractor</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Inter',sans-serif;background:#0f172a;color:#e2e8f0;min-height:100vh;display:flex;flex-direction:column}
        .header{background:linear-gradient(135deg,#1e293b,#0f172a);border-bottom:1px solid #1e293b;padding:16px 30px;display:flex;align-items:center;gap:15px}
        .header i{font-size:24px;color:#38bdf8}
        .header h1{font-size:20px;font-weight:700;color:#f1f5f9}
        .header span{font-size:12px;color:#64748b;margin-left:4px}

        /* Upload Page */
        .upload-page{max-width:700px;margin:80px auto;padding:20px;width:100%}
        .upload-card{background:#1e293b;border:2px dashed #334155;border-radius:16px;padding:60px 40px;text-align:center;transition:all .3s;cursor:pointer;position:relative}
        .upload-card:hover,.upload-card.dragover{border-color:#38bdf8;box-shadow:0 0 30px rgba(56,189,248,.1)}
        .upload-card .icon{width:80px;height:80px;background:linear-gradient(135deg,#0ea5e9,#6366f1);border-radius:20px;display:inline-flex;align-items:center;justify-content:center;margin-bottom:20px}
        .upload-card .icon i{font-size:32px;color:#fff}
        .upload-card h2{font-size:20px;font-weight:600;color:#f1f5f9;margin-bottom:8px}
        .upload-card p{color:#94a3b8;font-size:14px}
        .upload-card input[type="file"]{position:absolute;inset:0;opacity:0;cursor:pointer}
        .file-info{margin-top:15px;padding:10px 20px;background:#0f172a;border-radius:8px;display:none;font-size:14px;color:#38bdf8}
        .btn-extract-upload{display:inline-flex;align-items:center;gap:10px;margin-top:25px;padding:14px 36px;background:linear-gradient(135deg,#0ea5e9,#6366f1);color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:600;cursor:pointer;transition:all .3s}
        .btn-extract-upload:hover{transform:translateY(-2px);box-shadow:0 8px 25px rgba(14,165,233,.3)}
        .btn-extract-upload:disabled{opacity:.5;cursor:not-allowed;transform:none}
        .alert-error{background:#451a2b;border:1px solid #f43f5e;border-radius:10px;padding:15px 20px;margin-bottom:25px;color:#fda4af;font-size:14px}

        /* Preview Page */
        .toolbar{background:#1e293b;border-bottom:1px solid #334155;padding:10px 20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px}
        .toolbar-left{display:flex;align-items:center;gap:12px}
        .toolbar-center{display:flex;align-items:center;gap:8px}
        .toolbar-right{display:flex;align-items:center;gap:8px}
        .btn-back{color:#94a3b8;text-decoration:none;font-size:13px;display:flex;align-items:center;gap:6px;padding:6px 12px;border-radius:6px;transition:all .2s}
        .btn-back:hover{color:#fff;background:#334155}
        .file-label{font-size:13px;color:#f1f5f9;font-weight:500;max-width:250px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .btn-nav{background:#334155;color:#e2e8f0;border:none;width:32px;height:32px;border-radius:6px;cursor:pointer;font-size:12px;display:flex;align-items:center;justify-content:center;transition:all .2s}
        .btn-nav:hover{background:#475569}
        .btn-nav:disabled{opacity:.3;cursor:not-allowed}
        .page-info{font-size:13px;color:#94a3b8;min-width:80px;text-align:center}
        .btn-tool{padding:7px 14px;border-radius:7px;border:1px solid #334155;background:#1e293b;color:#e2e8f0;font-size:12px;font-weight:500;cursor:pointer;display:flex;align-items:center;gap:6px;transition:all .2s}
        .btn-tool:hover{background:#334155;border-color:#475569}
        .btn-tool.primary{background:linear-gradient(135deg,#0ea5e9,#6366f1);border:none;color:#fff}
        .btn-tool.primary:hover{box-shadow:0 4px 15px rgba(14,165,233,.3)}
        .btn-tool.primary:disabled{opacity:.4;cursor:not-allowed;box-shadow:none}
        .btn-tool.green{background:#065f46;color:#6ee7b7;border-color:#059669}
        .btn-tool.green:hover{background:#059669;color:#fff}
        .spinner-sm{width:14px;height:14px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite;display:none}
        @keyframes spin{to{transform:rotate(360deg)}}

        .canvas-area{flex:1;overflow:auto;display:flex;justify-content:center;padding:20px;background:#0a0f1a;position:relative}
        .canvas-wrapper{position:relative;display:inline-block;box-shadow:0 4px 30px rgba(0,0,0,.5)}
        .canvas-wrapper canvas{display:block}
        #overlayCanvas{position:absolute;top:0;left:0;cursor:crosshair}
        .draw-hint{position:absolute;top:10px;left:50%;transform:translateX(-50%);background:rgba(30,41,59,.9);color:#94a3b8;padding:8px 16px;border-radius:8px;font-size:12px;pointer-events:none;z-index:5;border:1px solid #334155}

        .bottom-panel{border-top:1px solid #334155;background:#1e293b}
        .panel-tabs{display:flex;border-bottom:1px solid #334155}
        .panel-tab{padding:10px 20px;font-size:13px;font-weight:500;color:#64748b;cursor:pointer;border-bottom:2px solid transparent;transition:all .2s}
        .panel-tab:hover{color:#94a3b8}
        .panel-tab.active{color:#38bdf8;border-bottom-color:#38bdf8}
        .panel-content{max-height:350px;overflow-y:auto;padding:16px 20px}
        .panel-content.hidden{display:none}

        /* Selections */
        .sel-list{display:flex;flex-wrap:wrap;gap:8px}
        .sel-chip{display:flex;align-items:center;gap:8px;padding:6px 12px;background:#0f172a;border:1px solid #334155;border-radius:8px;font-size:12px}
        .sel-chip .sel-color{width:10px;height:10px;border-radius:3px;flex-shrink:0}
        .sel-chip button{background:none;border:none;color:#f43f5e;cursor:pointer;font-size:14px;padding:0 2px}
        .sel-chip button:hover{color:#ff6b8a}
        .sel-empty{color:#475569;font-size:13px;font-style:italic}
        .sel-actions{display:flex;gap:8px;margin-top:12px}

        /* Results */
        .table-card{background:#0f172a;border:1px solid #334155;border-radius:10px;margin-bottom:12px;overflow:hidden}
        .table-card-header{padding:10px 16px;display:flex;align-items:center;justify-content:space-between;background:#1a2332;border-bottom:1px solid #334155}
        .table-card-header .label{font-size:13px;font-weight:600;color:#38bdf8}
        .table-card-header .title-text{margin-left:10px;color:#f1f5f9;font-weight:500;font-size:12px}
        .table-card-header .info{font-size:11px;color:#64748b;margin-left:10px}
        .table-card-header .btn-copy{padding:4px 10px;background:#334155;color:#94a3b8;border:none;border-radius:5px;font-size:11px;cursor:pointer;transition:all .2s}
        .table-card-header .btn-copy:hover{background:#475569;color:#fff}
        .table-card pre{padding:14px;overflow-x:auto;font-family:'Courier New',monospace;font-size:11px;line-height:1.5;color:#e2e8f0;white-space:pre;margin:0}
        .no-results{text-align:center;padding:30px;color:#475569;font-size:13px}
    </style>
</head>
<body>

<div class="header">
    <i class="fa-solid fa-file-lines"></i>
    <h1>PDF Table Extractor <span>v2.0</span></h1>
</div>

<?php if (!$isPreview): ?>
<!-- ════════════ UPLOAD PAGE ════════════ -->
<div class="upload-page">
    <?php if ($uploadError): ?>
        <div class="alert-error"><i class="fa-solid fa-circle-exclamation" style="margin-right:8px"></i><?= htmlspecialchars($uploadError) ?></div>
    <?php endif; ?>
    <form id="uploadForm" action="" method="POST" enctype="multipart/form-data">
        <div class="upload-card" id="dropZone">
            <input type="file" name="pdf_file" id="pdfFile" accept=".pdf">
            <div class="icon"><i class="fa-solid fa-cloud-arrow-up"></i></div>
            <h2>Drop your PDF here or click to browse</h2>
            <p>Supports PDF files up to 20MB</p>
            <div class="file-info" id="fileInfo"><i class="fa-solid fa-file-pdf" style="margin-right:8px"></i><span id="fileName"></span></div>
        </div>
        <div style="text-align:center">
            <button type="submit" class="btn-extract-upload" id="btnUpload" disabled>
                <i class="fa-solid fa-eye"></i>
                <span>Open & Preview</span>
            </button>
        </div>
    </form>
</div>
<script>
var fi=document.getElementById('pdfFile'),info=document.getElementById('fileInfo'),fn=document.getElementById('fileName'),btn=document.getElementById('btnUpload'),dz=document.getElementById('dropZone');
fi.addEventListener('change',function(){if(this.files.length){fn.textContent=this.files[0].name+' ('+(this.files[0].size/1024/1024).toFixed(2)+' MB)';info.style.display='inline-block';btn.disabled=false}});
dz.addEventListener('dragover',function(e){e.preventDefault();this.classList.add('dragover')});
dz.addEventListener('dragleave',function(){this.classList.remove('dragover')});
dz.addEventListener('drop',function(e){e.preventDefault();this.classList.remove('dragover');if(e.dataTransfer.files.length&&e.dataTransfer.files[0].type==='application/pdf'){fi.files=e.dataTransfer.files;fi.dispatchEvent(new Event('change'))}});
</script>

<?php else: ?>
<!-- ════════════ PREVIEW PAGE ════════════ -->
<div class="toolbar">
    <div class="toolbar-left">
        <a href="?" class="btn-back"><i class="fa-solid fa-arrow-left"></i> Back</a>
        <span class="file-label" title="<?= htmlspecialchars($originalName) ?>"><?= htmlspecialchars($originalName) ?></span>
    </div>
    <div class="toolbar-center">
        <button class="btn-nav" id="prevPage" disabled><i class="fa-solid fa-chevron-left"></i></button>
        <span class="page-info" id="pageInfo">Loading...</span>
        <button class="btn-nav" id="nextPage" disabled><i class="fa-solid fa-chevron-right"></i></button>
    </div>
    <div class="toolbar-right">
        <button class="btn-tool" id="btnAutoDetect"><i class="fa-solid fa-wand-magic-sparkles"></i> Auto Detect</button>
        <button class="btn-tool primary" id="btnExtract" disabled>
            <div class="spinner-sm" id="extractSpinner"></div>
            <i class="fa-solid fa-table-cells" id="extractIcon"></i>
            <span id="extractText">Extract (<span id="selCount">0</span>)</span>
        </button>
    </div>
</div>

<div class="canvas-area" id="canvasArea">
    <div class="draw-hint" id="drawHint"><i class="fa-solid fa-draw-polygon" style="margin-right:6px"></i>Click & drag to select table areas</div>
    <div class="canvas-wrapper" id="canvasWrapper">
        <canvas id="pdfCanvas"></canvas>
        <canvas id="overlayCanvas"></canvas>
    </div>
</div>

<div class="bottom-panel" id="bottomPanel">
    <div class="panel-tabs">
        <div class="panel-tab active" data-tab="selections">Selections <span id="selBadge" style="background:#334155;padding:1px 7px;border-radius:10px;font-size:11px;margin-left:4px">0</span></div>
        <div class="panel-tab" data-tab="results">Results <span id="resBadge" style="background:#334155;padding:1px 7px;border-radius:10px;font-size:11px;margin-left:4px">0</span></div>
    </div>
    <div class="panel-content" id="tabSelections">
        <div class="sel-list" id="selList">
            <div class="sel-empty">No selections yet. Draw rectangles on the PDF above.</div>
        </div>
        <div class="sel-actions" id="selActions" style="display:none">
            <button class="btn-tool" onclick="clearAll()" style="font-size:11px"><i class="fa-solid fa-trash"></i> Clear All</button>
        </div>
    </div>
    <div class="panel-content hidden" id="tabResults">
        <div class="no-results" id="noResults">Click <strong>Extract</strong> or <strong>Auto Detect</strong> to see results here.</div>
        <div id="resultsContent"></div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
<script>
(function() {
    var FILE = <?= json_encode($previewFile) ?>;
    var FILENAME = <?= json_encode(pathinfo($originalName, PATHINFO_FILENAME)) ?>;

    // PDF.js setup
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.worker.min.js';

    var pdfDoc = null, currentPage = 1, totalPages = 0, scale = 1, pdfPageHeight = 0;
    var selections = [], selIdCounter = 0;
    var isDrawing = false, drawStartX = 0, drawStartY = 0;
    var colors = ['#38bdf8','#f59e0b','#a78bfa','#34d399','#f87171','#fb923c','#e879f9','#22d3ee'];

    var pdfCanvas = document.getElementById('pdfCanvas');
    var pdfCtx = pdfCanvas.getContext('2d');
    var overlay = document.getElementById('overlayCanvas');
    var overlayCtx = overlay.getContext('2d');

    // Load PDF
    pdfjsLib.getDocument('uploads/' + FILE).promise.then(function(doc) {
        pdfDoc = doc;
        totalPages = doc.numPages;
        renderPage(1);
        document.getElementById('prevPage').disabled = true;
        document.getElementById('nextPage').disabled = (totalPages <= 1);
    }).catch(function(err) {
        document.getElementById('pageInfo').textContent = 'Error loading PDF';
        console.error(err);
    });

    function renderPage(num) {
        currentPage = num;
        document.getElementById('pageInfo').textContent = 'Page ' + num + ' / ' + totalPages;
        document.getElementById('prevPage').disabled = (num <= 1);
        document.getElementById('nextPage').disabled = (num >= totalPages);

        pdfDoc.getPage(num).then(function(page) {
            var container = document.getElementById('canvasArea');
            var maxW = container.clientWidth - 40;
            var maxH = container.clientHeight - 40;
            var vp1 = page.getViewport({scale: 1});
            pdfPageHeight = vp1.height;

            scale = maxW / vp1.width;
            var scaleH = maxH / vp1.height;
            if (scaleH < scale) scale = scaleH;
            if (scale > 2) scale = 2;
            if (scale < 0.1) scale = 0.1;

            var viewport = page.getViewport({scale: scale});
            pdfCanvas.width = viewport.width;
            pdfCanvas.height = viewport.height;
            overlay.width = viewport.width;
            overlay.height = viewport.height;

            page.render({canvasContext: pdfCtx, viewport: viewport}).promise.then(function() {
                redrawOverlay();
            });
        });
    }

    // Coordinate conversion
    function pdfToCanvas(px, py) {
        return { x: px * scale, y: (pdfPageHeight - py) * scale };
    }
    function canvasToPdf(cx, cy) {
        return { x: cx / scale, y: pdfPageHeight - (cy / scale) };
    }

    // Overlay drawing
    function redrawOverlay() {
        overlayCtx.clearRect(0, 0, overlay.width, overlay.height);
        selections.forEach(function(sel) {
            if (sel.page !== currentPage) return;
            var tl = pdfToCanvas(sel.x1, sel.y2);
            var br = pdfToCanvas(sel.x2, sel.y1);
            var w = br.x - tl.x, h = br.y - tl.y;
            var c = colors[(sel.id - 1) % colors.length];

            overlayCtx.fillStyle = hexToRgba(c, 0.1);
            overlayCtx.fillRect(tl.x, tl.y, w, h);
            overlayCtx.strokeStyle = c;
            overlayCtx.lineWidth = 2;
            overlayCtx.strokeRect(tl.x, tl.y, w, h);

            // Label
            overlayCtx.fillStyle = c;
            overlayCtx.font = 'bold 13px Inter, sans-serif';
            overlayCtx.fillText('#' + sel.id, tl.x + 4, tl.y + 16);

            // Delete button
            overlayCtx.fillStyle = 'rgba(244,63,94,0.85)';
            overlayCtx.fillRect(tl.x + w - 20, tl.y, 20, 20);
            overlayCtx.fillStyle = '#fff';
            overlayCtx.font = 'bold 14px sans-serif';
            overlayCtx.fillText('\u00d7', tl.x + w - 14, tl.y + 15);
        });
    }

    function hexToRgba(hex, a) {
        var r = parseInt(hex.slice(1,3),16), g = parseInt(hex.slice(3,5),16), b = parseInt(hex.slice(5,7),16);
        return 'rgba('+r+','+g+','+b+','+a+')';
    }

    // Mouse interaction
    overlay.addEventListener('mousedown', function(e) {
        var rect = overlay.getBoundingClientRect();
        var mx = e.clientX - rect.left, my = e.clientY - rect.top;

        // Check delete button click
        for (var i = selections.length - 1; i >= 0; i--) {
            var sel = selections[i];
            if (sel.page !== currentPage) continue;
            var tl = pdfToCanvas(sel.x1, sel.y2);
            var br = pdfToCanvas(sel.x2, sel.y1);
            if (mx >= tl.x + (br.x - tl.x) - 20 && mx <= tl.x + (br.x - tl.x) && my >= tl.y && my <= tl.y + 20) {
                selections.splice(i, 1);
                redrawOverlay();
                updateSelectionUI();
                return;
            }
        }

        isDrawing = true;
        drawStartX = mx;
        drawStartY = my;
    });

    overlay.addEventListener('mousemove', function(e) {
        if (!isDrawing) return;
        var rect = overlay.getBoundingClientRect();
        var mx = Math.max(0, Math.min(e.clientX - rect.left, overlay.width));
        var my = Math.max(0, Math.min(e.clientY - rect.top, overlay.height));
        redrawOverlay();
        overlayCtx.strokeStyle = '#f59e0b';
        overlayCtx.lineWidth = 2;
        overlayCtx.setLineDash([6, 4]);
        overlayCtx.strokeRect(drawStartX, drawStartY, mx - drawStartX, my - drawStartY);
        overlayCtx.setLineDash([]);
    });

    overlay.addEventListener('mouseup', function(e) {
        if (!isDrawing) return;
        isDrawing = false;
        var rect = overlay.getBoundingClientRect();
        var ex = Math.max(0, Math.min(e.clientX - rect.left, overlay.width));
        var ey = Math.max(0, Math.min(e.clientY - rect.top, overlay.height));

        if (Math.abs(ex - drawStartX) < 15 || Math.abs(ey - drawStartY) < 15) {
            redrawOverlay();
            return;
        }

        var cx1 = Math.min(drawStartX, ex), cy1 = Math.min(drawStartY, ey);
        var cx2 = Math.max(drawStartX, ex), cy2 = Math.max(drawStartY, ey);

        var p1 = canvasToPdf(cx1, cy1);
        var p2 = canvasToPdf(cx2, cy2);

        selIdCounter++;
        selections.push({
            id: selIdCounter,
            page: currentPage,
            x1: Math.min(p1.x, p2.x), y1: Math.min(p1.y, p2.y),
            x2: Math.max(p1.x, p2.x), y2: Math.max(p1.y, p2.y)
        });

        redrawOverlay();
        updateSelectionUI();
    });

    overlay.addEventListener('mouseleave', function() {
        if (isDrawing) { isDrawing = false; redrawOverlay(); }
    });

    // Page navigation
    document.getElementById('prevPage').addEventListener('click', function() { if (currentPage > 1) renderPage(currentPage - 1); });
    document.getElementById('nextPage').addEventListener('click', function() { if (currentPage < totalPages) renderPage(currentPage + 1); });

    // Selection UI
    function updateSelectionUI() {
        var count = selections.length;
        document.getElementById('selCount').textContent = count;
        document.getElementById('selBadge').textContent = count;
        document.getElementById('btnExtract').disabled = (count === 0);
        document.getElementById('selActions').style.display = count > 0 ? 'flex' : 'none';

        var list = document.getElementById('selList');
        if (count === 0) {
            list.innerHTML = '<div class="sel-empty">No selections yet. Draw rectangles on the PDF above.</div>';
            return;
        }
        list.innerHTML = selections.map(function(s) {
            var c = colors[(s.id - 1) % colors.length];
            return '<div class="sel-chip">' +
                '<span class="sel-color" style="background:' + c + '"></span>' +
                '<span>#' + s.id + ' &middot; P' + s.page + '</span>' +
                '<button onclick="removeSel(' + s.id + ')" title="Remove">&times;</button>' +
                '</div>';
        }).join('');
    }

    window.removeSel = function(id) {
        selections = selections.filter(function(s) { return s.id !== id; });
        redrawOverlay();
        updateSelectionUI();
    };

    window.clearAll = function() {
        selections = [];
        redrawOverlay();
        updateSelectionUI();
    };

    // Tab switching
    document.querySelectorAll('.panel-tab').forEach(function(tab) {
        tab.addEventListener('click', function() {
            document.querySelectorAll('.panel-tab').forEach(function(t) { t.classList.remove('active'); });
            this.classList.add('active');
            var target = this.getAttribute('data-tab');
            document.getElementById('tabSelections').classList.toggle('hidden', target !== 'selections');
            document.getElementById('tabResults').classList.toggle('hidden', target !== 'results');
        });
    });

    // Extract
    document.getElementById('btnExtract').addEventListener('click', function() {
        if (selections.length === 0) return;
        var btn = this;
        btn.disabled = true;
        document.getElementById('extractSpinner').style.display = 'inline-block';
        document.getElementById('extractIcon').style.display = 'none';

        fetch('', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action: 'extract',
                file: FILE,
                selections: selections.map(function(s) { return {page: s.page, x1: s.x1, y1: s.y1, x2: s.x2, y2: s.y2, id: s.id}; })
            })
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            btn.disabled = false;
            document.getElementById('extractSpinner').style.display = 'none';
            document.getElementById('extractIcon').style.display = '';
            if (data.error) { alert(data.error); return; }
            displayResults(data.tables || []);
        })
        .catch(function(err) {
            btn.disabled = false;
            document.getElementById('extractSpinner').style.display = 'none';
            document.getElementById('extractIcon').style.display = '';
            alert('Error: ' + err.message);
        });
    });

    // Auto Detect
    document.getElementById('btnAutoDetect').addEventListener('click', function() {
        var btn = this;
        btn.disabled = true;
        btn.innerHTML = '<div class="spinner-sm" style="display:inline-block"></div> Detecting...';

        fetch('', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'auto_detect', file: FILE })
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles"></i> Auto Detect';
            if (data.error) { alert(data.error); return; }

            // Show red rects as selections on overlay
            if (data.redRects && data.redRects.length > 0) {
                data.redRects.forEach(function(r) {
                    selIdCounter++;
                    selections.push({
                        id: selIdCounter, page: 1,
                        x1: r.x1, y1: r.y1, x2: r.x2, y2: r.y2
                    });
                });
                redrawOverlay();
                updateSelectionUI();
            }

            displayResults(data.tables || []);
        })
        .catch(function(err) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles"></i> Auto Detect';
            alert('Error: ' + err.message);
        });
    });

    // Display results
    function displayResults(tables) {
        // Switch to results tab
        document.querySelectorAll('.panel-tab').forEach(function(t) { t.classList.remove('active'); });
        document.querySelector('[data-tab="results"]').classList.add('active');
        document.getElementById('tabSelections').classList.add('hidden');
        document.getElementById('tabResults').classList.remove('hidden');

        var content = document.getElementById('resultsContent');
        var noRes = document.getElementById('noResults');
        document.getElementById('resBadge').textContent = tables.length;

        if (!tables.length) {
            noRes.style.display = 'block';
            noRes.innerHTML = '<i class="fa-solid fa-magnifying-glass" style="font-size:20px;display:block;margin-bottom:8px"></i>No tables found in the selected areas.';
            content.innerHTML = '';
            return;
        }
        noRes.style.display = 'none';

        var downloadBtn = '<button class="btn-tool green" onclick="downloadAll()" style="margin-bottom:12px"><i class="fa-solid fa-download"></i> Download All as TXT</button>';
        content.innerHTML = downloadBtn + tables.map(function(t, i) {
            var tbl = t.table;
            if (!tbl) return '<div class="table-card"><div class="table-card-header"><span class="label">Selection #' + (t.selId || (i+1)) + ' - Page ' + t.page + '</span><span class="info" style="color:#f43f5e">No table data found</span></div></div>';
            return '<div class="table-card">' +
                '<div class="table-card-header"><div>' +
                '<span class="label">Table ' + (i+1) + ' - Page ' + t.page + '</span>' +
                (tbl.title ? '<span class="title-text">' + esc(tbl.title) + '</span>' : '') +
                '<span class="info">' + tbl.rows + ' rows &times; ' + tbl.columns + ' cols</span>' +
                '</div><button class="btn-copy" onclick="copyTable(this)"><i class="fa-regular fa-copy"></i> Copy</button></div>' +
                '<pre>' + (tbl.title ? esc(tbl.title) + '\n' : '') + esc(tbl.text) + '</pre></div>';
        }).join('');
    }

    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

    window.copyTable = function(btn) {
        var pre = btn.closest('.table-card').querySelector('pre');
        navigator.clipboard.writeText(pre.textContent).then(function() {
            var orig = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Copied!';
            btn.style.color = '#6ee7b7';
            setTimeout(function() { btn.innerHTML = orig; btn.style.color = ''; }, 2000);
        });
    };

    window.downloadAll = function() {
        var pres = document.querySelectorAll('#resultsContent .table-card pre');
        var content = '';
        pres.forEach(function(pre, i) {
            content += '=== Table ' + (i+1) + ' ===\n' + pre.textContent + '\n\n';
        });
        if (!content.trim()) { content = 'No tables extracted.\n'; }
        var blob = new Blob([content], {type: 'text/plain;charset=utf-8'});
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = FILENAME + '_tables.txt';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    };
})();
</script>
<?php endif; ?>

</body>
</html>
