<?php
declare(strict_types=1);

@ini_set('max_file_uploads', '100');
@ini_set('max_execution_time', '300');
@ini_set('max_input_time', '300');
@ini_set('memory_limit', '512M');

$criteria = require __DIR__ . '/src/criteria.php';
require __DIR__ . '/src/CvFilter.php';

$filter = new CvFilter($criteria);
$positions = $filter->positions();
$general = $filter->general();
$source = $criteria['source'] ?? ['name' => 'Criteriososos.docx', 'areas' => []];
$results = [];
$errors = [];

$selectedPositionRaw = $_POST['position'] ?? 'all';
$selectedPosition = $selectedPositionRaw !== 'all' && is_numeric($selectedPositionRaw)
    ? (int) $selectedPositionRaw
    : null;

$defaultMinMatches = (int) $general['min_keyword_matches'];
$minMatches = isset($_POST['min_matches'])
    ? max(1, min(10, (int) $_POST['min_matches']))
    : $defaultMinMatches;
$customKeywordsRaw = trim((string) ($_POST['custom_keywords'] ?? ''));
$customKeywords = parseKeywordInput($customKeywordsRaw);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads';

    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0775, true)) {
        $errors[] = 'No se pudo crear la carpeta de subidas.';
    }

    if (!is_writable($uploadDirectory)) {
        $errors[] = 'La carpeta uploads no tiene permisos de escritura.';
    }

    $uploadedFiles = normalizeUploadedFiles($_FILES['cvs'] ?? []);

    if (count($uploadedFiles) === 0) {
        $errors[] = 'Sube al menos un CV.';
    }

    foreach ($uploadedFiles as $file) {
        if (count($errors) > 0 && !is_writable($uploadDirectory)) {
            break;
        }

        $result = [
            'original_name' => $file['name'] ?? 'archivo',
            'stored_name' => '',
            'error' => '',
            'note' => '',
            'text_length' => 0,
            'profile' => [
                'name' => 'No detectado',
                'cycle' => [
                    'visible' => false,
                    'valid' => false,
                    'label' => 'No visible',
                    'value' => null,
                ],
                'careers' => [],
                'career_label' => 'No detectada',
                'experience' => [
                    'has_experience' => false,
                    'label' => 'No detectada',
                    'matches' => [],
                ],
                'degree_block' => [
                    'blocked' => false,
                    'terms' => [],
                ],
            ],
            'custom_keyword_checks' => [],
            'search_text' => '',
            'evaluations' => [],
        ];

        try {
            validateUploadedFile($file, $general);

            $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
            $storedName = buildStoredFilename((string) $file['name'], $extension);
            $storedPath = $uploadDirectory . DIRECTORY_SEPARATOR . $storedName;

            if (!move_uploaded_file((string) $file['tmp_name'], $storedPath)) {
                throw new RuntimeException('No se pudo guardar el archivo subido.');
            }

            $extracted = $filter->extractTextFromFile($storedPath, $extension);
            $text = trim($extracted['text']);

            if (strlen($text) < 20) {
                throw new RuntimeException('No se extrajo texto suficiente del CV. Se intento leer el PDF y aplicar OCR automatico; si sigue fallando, instala Tesseract + Poppler o sube DOCX/TXT.');
            }

            $evaluations = $filter->evaluateText($text, $selectedPosition, $minMatches);

            $result['stored_name'] = $storedName;
            $result['note'] = $extracted['note'];
            $result['text_length'] = strlen($text);
            $result['profile'] = $filter->extractProfile($text);
            $result['custom_keyword_checks'] = $filter->auditKeywords($text, $customKeywords);
            $result['search_text'] = $filter->searchableText($text);
            $result['evaluations'] = $evaluations;
        } catch (Throwable $exception) {
            $result['error'] = $exception->getMessage();
        }

        $results[] = $result;
    }
}

$positionsByArea = [];

foreach ($positions as $index => $position) {
    $positionsByArea[$position['area']][$index] = $position;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function normalizeUploadedFiles(array $files): array
{
    if (!isset($files['name'])) {
        return [];
    }

    if (!is_array($files['name'])) {
        return [$files];
    }

    $normalized = [];
    $total = count($files['name']);

    for ($i = 0; $i < $total; $i++) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        $normalized[] = [
            'name' => $files['name'][$i] ?? '',
            'type' => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$i] ?? 0,
        ];
    }

    return $normalized;
}

function validateUploadedFile(array $file, array $general): void
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException(uploadErrorMessage($errorCode));
    }

    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedExtensions = $general['allowed_extensions'];

    if (!in_array($extension, $allowedExtensions, true)) {
        throw new RuntimeException('Formato no permitido. Usa DOCX, PDF o TXT.');
    }

    $maxBytes = (int) $general['max_upload_mb'] * 1024 * 1024;

    if ((int) ($file['size'] ?? 0) > $maxBytes) {
        throw new RuntimeException('El archivo supera el maximo de ' . (int) $general['max_upload_mb'] . ' MB.');
    }

    if (!is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('La subida no es valida.');
    }
}

function uploadErrorMessage(int $errorCode): string
{
    $messages = [
        UPLOAD_ERR_INI_SIZE => 'El archivo supera el limite configurado en PHP.',
        UPLOAD_ERR_FORM_SIZE => 'El archivo supera el limite del formulario.',
        UPLOAD_ERR_PARTIAL => 'El archivo se subio incompleto.',
        UPLOAD_ERR_NO_FILE => 'No se recibio archivo.',
        UPLOAD_ERR_NO_TMP_DIR => 'PHP no encontro carpeta temporal.',
        UPLOAD_ERR_CANT_WRITE => 'PHP no pudo escribir el archivo.',
        UPLOAD_ERR_EXTENSION => 'Una extension de PHP detuvo la subida.',
    ];

    return $messages[$errorCode] ?? 'No se pudo subir el archivo.';
}

function buildStoredFilename(string $originalName, string $extension): string
{
    $base = pathinfo($originalName, PATHINFO_FILENAME);
    $base = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $base) ?? 'cv';
    $base = trim($base, '.-');

    if ($base === '') {
        $base = 'cv';
    }

    try {
        $token = bin2hex(random_bytes(4));
    } catch (Throwable $exception) {
        $token = uniqid('', true);
    }

    return date('Ymd_His') . '_' . $token . '_' . $base . '.' . $extension;
}

function statusClass(string $status): string
{
    $map = [
        'APTO' => 'is-fit',
        'OBSERVADO' => 'is-review',
        'NO APTO' => 'is-out',
    ];

    return $map[$status] ?? 'is-out';
}

function shortList(array $items, int $limit = 12): array
{
    return array_slice($items, 0, $limit);
}

function readableBytes(int $length): string
{
    if ($length < 1000) {
        return $length . ' caracteres';
    }

    return number_format($length / 1000, 1) . 'k caracteres';
}

function parseKeywordInput(string $value): array
{
    $parts = preg_split('/[\r\n,;]+/', $value) ?: [];
    $keywords = [];
    $seen = [];

    foreach ($parts as $part) {
        $keyword = trim($part);
        $key = function_exists('mb_strtolower') ? mb_strtolower($keyword, 'UTF-8') : strtolower($keyword);

        if ($keyword === '' || isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $keywords[] = $keyword;
    }

    return $keywords;
}

function keywordCheckClass(bool $matches): string
{
    return $matches ? 'is-present' : 'is-missing';
}

function keywordCheckText(bool $matches): string
{
    return $matches ? 'Coincide' : 'No coincide';
}

function initialsFromName(string $name): string
{
    if ($name === 'No detectado') {
        return 'CV';
    }

    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = '';

    foreach (array_slice(array_filter($parts), 0, 2) as $part) {
        $initials .= function_exists('mb_substr') ? mb_substr($part, 0, 1, 'UTF-8') : substr($part, 0, 1);
    }

    return $initials !== '' ? strtoupper($initials) : 'CV';
}

function yesNoClass(bool $value): string
{
    return $value ? 'is-ok' : 'is-warn';
}

function academicConditionText(array $degreeBlock): string
{
    if (($degreeBlock['blocked'] ?? false) === true) {
        $terms = $degreeBlock['terms'] ?? [];

        return 'No admitido: ' . implode(', ', $terms);
    }

    return 'Admitido: no titulado/bachiller detectado';
}

function academicConditionClass(array $degreeBlock): string
{
    return (($degreeBlock['blocked'] ?? false) === true) ? 'is-danger' : 'is-ok';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Filtro de CV</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
    <main class="app-shell">
        <section class="toolbar" aria-labelledby="page-title">
            <div>
                <p class="eyebrow">Filtro avanzado</p>
                <h1 id="page-title">Filtro de CV segun criterios</h1>
            </div>
            <div class="criteria-pill">
                <span><?= e((string) count($positions)); ?></span>
                <small>puestos</small>
            </div>
        </section>

        <section class="panel">
            <form method="post" enctype="multipart/form-data" class="upload-form">
                <input type="hidden" name="MAX_FILE_SIZE" value="<?= e((string) ((int) $general['max_upload_mb'] * 1024 * 1024)); ?>">

                <div class="field file-field">
                    <label for="cvs">CVs</label>
                    <input id="cvs" name="cvs[]" type="file" accept=".docx,.pdf,.txt" multiple required>
                    <span>DOCX, PDF o TXT · max. <?= e((string) $general['max_upload_mb']); ?> MB · puedes seleccionar varios CVs y evaluarlos en un solo envío.</span>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="position">Puesto objetivo</label>
                        <select id="position" name="position">
                            <option value="all" <?= $selectedPositionRaw === 'all' ? 'selected' : ''; ?>>Todos los puestos</option>
                            <?php foreach ($positionsByArea as $area => $areaPositions): ?>
                                <optgroup label="<?= e((string) $area); ?>">
                                    <?php foreach ($areaPositions as $index => $position): ?>
                                        <option value="<?= e((string) $index); ?>" <?= (string) $selectedPositionRaw === (string) $index ? 'selected' : ''; ?>>
                                            <?= e((string) $position['role']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field compact">
                        <label for="min_matches">Evidencias minimas</label>
                        <input id="min_matches" name="min_matches" type="number" min="1" max="10" value="<?= e((string) $minMatches); ?>">
                    </div>
                </div>

                <div class="field keyword-field">
                    <label for="custom_keywords">Palabras clave a verificar</label>
                    <textarea id="custom_keywords" name="custom_keywords" rows="3" placeholder="Ej: Python, Canva, reclutamiento, Google Sheets"><?= e($customKeywordsRaw); ?></textarea>
                    <span>Separa por comas, punto y coma o saltos de linea. En resultados tambien podras seguir escribiendo.</span>
                </div>

                <button type="submit" class="primary-button">Evaluar CVs</button>
            </form>
        </section>

        <?php if (count($errors) > 0): ?>
            <section class="notice is-error">
                <?php foreach ($errors as $error): ?>
                    <p><?= e((string) $error); ?></p>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php if (count($results) > 0): ?>
            <section class="results" aria-label="Resultados">
                <div class="section-heading">
                    <h2>Resultados</h2>
                    <p><?= e((string) count($results)); ?> archivo(s) procesado(s)</p>
                </div>

                <div class="live-search-panel">
                    <div>
                        <label for="liveKeywordInput">Buscar palabras al escribir</label>
                        <p>Escribe una o varias palabras y cada CV marcara si coincide o no.</p>
                    </div>
                    <input id="liveKeywordInput" type="text" value="<?= e($customKeywordsRaw); ?>" placeholder="Ej: Excel, entrevistas, SQL">
                </div>

                <?php foreach ($results as $result): ?>
                    <?php $best = $result['evaluations'][0] ?? null; ?>
                    <article class="result-card" data-search-text="<?= e((string) $result['search_text']); ?>">
                        <div class="result-header">
                            <div>
                                <h3><?= e((string) $result['original_name']); ?></h3>
                                <?php if ($result['note'] !== ''): ?>
                                    <p><?= e((string) $result['note']); ?> · <?= e(readableBytes((int) $result['text_length'])); ?></p>
                                <?php endif; ?>
                            </div>

                            <?php if ($best !== null): ?>
                                <div class="status-stack">
                                    <span class="status <?= e(statusClass((string) $best['status'])); ?>"><?= e((string) $best['status']); ?></span>
                                    <strong><?= e((string) $best['score']); ?>%</strong>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($result['error'] !== ''): ?>
                            <div class="notice is-error inline">
                                <p><?= e((string) $result['error']); ?></p>
                            </div>
                        <?php elseif ($best !== null): ?>
                            <div class="candidate-profile">
                                <div class="candidate-avatar"><?= e(initialsFromName((string) $result['profile']['name'])); ?></div>
                                <div>
                                    <span>Nombre extraido</span>
                                    <strong><?= e((string) $result['profile']['name']); ?></strong>
                                </div>
                                <div>
                                    <span>Ciclo detectado</span>
                                    <strong><?= e((string) $result['profile']['cycle']['label']); ?></strong>
                                </div>
                                <div>
                                    <span>Carrera extraida</span>
                                    <strong><?= e((string) $result['profile']['career_label']); ?></strong>
                                </div>
                                <div>
                                    <span>Experiencia</span>
                                    <strong class="mini-state <?= e(yesNoClass((bool) $result['profile']['experience']['has_experience'])); ?>">
                                        <?= e((string) $result['profile']['experience']['label']); ?>
                                    </strong>
                                </div>
                                <div>
                                    <span>Condicion academica</span>
                                    <strong class="mini-state <?= e(academicConditionClass($result['profile']['degree_block'])); ?>">
                                        <?= e(academicConditionText($result['profile']['degree_block'])); ?>
                                    </strong>
                                </div>
                            </div>

                            <div class="summary-grid">
                                <div>
                                    <span>Area</span>
                                    <strong><?= e((string) $best['area']); ?></strong>
                                </div>
                                <div>
                                    <span>Puesto</span>
                                    <strong><?= e((string) $best['role']); ?></strong>
                                </div>
                                <div>
                                    <span>Ciclo</span>
                                    <strong><?= e((string) $best['cycle']['label']); ?></strong>
                                </div>
                                <div>
                                    <span>Carrera para puesto</span>
                                    <strong><?= count($best['career_matches']) > 0 ? e(implode(', ', $best['career_matches'])) : 'No detectada'; ?></strong>
                                </div>
                            </div>

                            <div class="keyword-check-panel live-keyword-results">
                                <?php if (count($result['custom_keyword_checks']) > 0): ?>
                                    <div class="block-title">
                                        <span>Palabras escritas</span>
                                        <strong><?= e((string) count($result['custom_keyword_checks'])); ?></strong>
                                    </div>
                                    <div class="keyword-check-grid">
                                        <?php foreach ($result['custom_keyword_checks'] as $check): ?>
                                            <span class="keyword-check <?= e(keywordCheckClass((bool) $check['matches'])); ?>">
                                                <strong><?= e((string) $check['term']); ?></strong>
                                                <em><?= e(keywordCheckText((bool) $check['matches'])); ?></em>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="experience-block">
                                <div class="block-title">
                                    <span>Experiencia detectada</span>
                                    <strong><?= ((bool) $result['profile']['experience']['has_experience']) ? 'Si' : 'No'; ?></strong>
                                </div>

                                <?php if (count($result['profile']['experience']['matches']) > 0): ?>
                                    <div class="chips">
                                        <?php foreach (shortList($result['profile']['experience']['matches'], 10) as $experience): ?>
                                            <span><?= e((string) $experience); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="muted">No se encontraron practicas, voluntariados, proyectos, trabajos, cursos o certificaciones.</p>
                                <?php endif; ?>
                            </div>

                            <div class="evidence-block">
                                <div class="block-title">
                                    <span>Evidencias</span>
                                    <strong><?= e((string) $best['keyword_count']); ?>/<?= e((string) $best['required_keyword_count']); ?></strong>
                                </div>

                                <?php if (count($best['keyword_matches']) > 0): ?>
                                    <div class="chips">
                                        <?php foreach (shortList($best['keyword_matches']) as $keyword): ?>
                                            <span><?= e((string) $keyword); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="muted">Sin evidencias detectadas.</p>
                                <?php endif; ?>
                            </div>

                            <details class="details">
                                <summary>Ver diagnostico</summary>

                                <div class="diagnosis">
                                    <div>
                                        <h4>Motivos</h4>
                                        <?php if (count($best['reasons']) > 0): ?>
                                            <ul>
                                                <?php foreach ($best['reasons'] as $reason): ?>
                                                    <li><?= e((string) $reason); ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <p class="muted">Sin motivos adicionales.</p>
                                        <?php endif; ?>
                                    </div>

                                    <div>
                                        <h4>Faltantes</h4>
                                        <?php if (count($best['missing']) > 0): ?>
                                            <ul>
                                                <?php foreach ($best['missing'] as $missing): ?>
                                                    <li><?= e((string) $missing); ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <p class="muted">No hay faltantes principales.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <?php if (count($result['evaluations']) > 1): ?>
                                    <div class="alternatives">
                                        <h4>Mejores coincidencias</h4>
                                        <?php foreach (shortList($result['evaluations'], 4) as $evaluation): ?>
                                            <div class="alternative-row">
                                                <span class="status <?= e(statusClass((string) $evaluation['status'])); ?>"><?= e((string) $evaluation['status']); ?></span>
                                                <span><?= e((string) $evaluation['area']); ?> · <?= e((string) $evaluation['role']); ?></span>
                                                <strong><?= e((string) $evaluation['score']); ?>%</strong>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </main>

    <script>
        (function () {
            var input = document.getElementById('liveKeywordInput');
            var cards = Array.prototype.slice.call(document.querySelectorAll('.result-card[data-search-text]'));

            if (!input || cards.length === 0) {
                return;
            }

            function normalize(value) {
                return value
                    .toLowerCase()
                    .normalize('NFD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .replace(/[^\p{L}\p{N}+#.]+/gu, ' ')
                    .trim();
            }

            function splitKeywords(value) {
                var seen = {};

                return value
                    .split(/[\n,;]+/)
                    .map(function (item) {
                        return item.trim();
                    })
                    .filter(function (item) {
                        var key = normalize(item);

                        if (!key || seen[key]) {
                            return false;
                        }

                        seen[key] = true;
                        return true;
                    });
            }

            function termMatches(text, term) {
                var normalizedTerm = normalize(term);

                if (!normalizedTerm) {
                    return false;
                }

                if (normalizedTerm.indexOf(' ') !== -1) {
                    return text.indexOf(normalizedTerm) !== -1;
                }

                var escaped = normalizedTerm.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                var regex = new RegExp('(^|[^a-z0-9])' + escaped + '([^a-z0-9]|$)', 'i');

                return regex.test(text);
            }

            function renderChecks(target, checks) {
                if (checks.length === 0) {
                    target.innerHTML = '';
                    return;
                }

                var matches = checks.filter(function (check) {
                    return check.matches;
                }).length;

                target.innerHTML =
                    '<div class="block-title">' +
                        '<span>Palabras escritas</span>' +
                        '<strong>' + matches + '/' + checks.length + '</strong>' +
                    '</div>' +
                    '<div class="keyword-check-grid">' +
                        checks.map(function (check) {
                            var className = check.matches ? 'is-present' : 'is-missing';
                            var text = check.matches ? 'Coincide' : 'No coincide';
                            return '<span class="keyword-check ' + className + '">' +
                                '<strong>' + escapeHtml(check.term) + '</strong>' +
                                '<em>' + text + '</em>' +
                            '</span>';
                        }).join('') +
                    '</div>';
            }

            function escapeHtml(value) {
                return value.replace(/[&<>"']/g, function (character) {
                    return {
                        '&': '&amp;',
                        '<': '&lt;',
                        '>': '&gt;',
                        '"': '&quot;',
                        "'": '&#039;'
                    }[character];
                });
            }

            function update() {
                var keywords = splitKeywords(input.value);

                cards.forEach(function (card) {
                    var text = card.getAttribute('data-search-text') || '';
                    var target = card.querySelector('.live-keyword-results');

                    if (!target) {
                        return;
                    }

                    renderChecks(target, keywords.map(function (keyword) {
                        return {
                            term: keyword,
                            matches: termMatches(text, keyword)
                        };
                    }));
                });
            }

            input.addEventListener('input', update);
            update();
        }());
    </script>
</body>
</html>
