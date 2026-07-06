<?php

class CvFilter
{
    private array $criteria;

    public function __construct(array $criteria)
    {
        $this->criteria = $criteria;
    }

    public function positions(): array
    {
        return $this->criteria['positions'];
    }

    public function general(): array
    {
        return $this->criteria['general'];
    }

    public function extractTextFromFile(string $path, string $extension): array
    {
        $extension = strtolower($extension);

        if ($extension === 'txt') {
            $text = file_get_contents($path);

            return [
                'text' => is_string($text) ? $text : '',
                'note' => 'Texto leido desde TXT.',
            ];
        }

        if ($extension === 'docx') {
            return $this->extractDocxText($path);
        }

        if ($extension === 'pdf') {
            return $this->extractPdfText($path);
        }

        throw new RuntimeException('Formato no compatible. Usa DOCX, PDF o TXT.');
    }

    public function extractProfile(string $text): array
    {
        $normalizedText = $this->normalize($text);
        $careerMatches = $this->findMatches($normalizedText, $this->allCareerTerms());
        $careerGuess = '';
        $cycle = $this->detectCycle($normalizedText);
        $degreeBlock = $this->detectDisallowedDegree($normalizedText);
        $experience = $this->detectExperience($normalizedText);

        if (count($careerMatches) === 0) {
            $careerGuess = $this->extractCareerGuessFromLines($text);
        }

        return [
            'name' => $this->extractCandidateName($text),
            'cycle' => $cycle,
            'careers' => $careerMatches,
            'career_label' => count($careerMatches) > 0 ? implode(', ', $careerMatches) : $careerGuess,
            'experience' => $experience,
            'degree_block' => $degreeBlock,
        ];
    }

    public function auditKeywords(string $text, array $keywords): array
    {
        $normalizedText = $this->normalize($text);
        $results = [];
        $seen = [];

        foreach ($keywords as $keyword) {
            $keyword = trim((string) $keyword);
            $normalizedKeyword = $this->normalize($keyword);

            if ($keyword === '' || $normalizedKeyword === '' || isset($seen[$normalizedKeyword])) {
                continue;
            }

            $seen[$normalizedKeyword] = true;
            $results[] = [
                'term' => $keyword,
                'matches' => $this->containsTerm($normalizedText, $keyword),
            ];
        }

        return $results;
    }

    public function searchableText(string $text): string
    {
        return substr($this->normalize($text), 0, 120000);
    }

    public function evaluateText(string $text, ?int $positionIndex, int $minMatches): array
    {
        $normalizedText = $this->normalize($text);
        $positions = $this->positions();

        if ($positionIndex !== null && isset($positions[$positionIndex])) {
            $positions = [$positionIndex => $positions[$positionIndex]];
        }

        $cycle = $this->detectCycle($normalizedText);
        $degreeBlock = $this->detectDisallowedDegree($normalizedText);
        $evaluations = [];

        foreach ($positions as $index => $position) {
            $careerMatches = $this->findMatches($normalizedText, $position['careers']);
            $keywordMatches = $this->findMatches($normalizedText, $position['keywords']);
            $keywordCount = count($keywordMatches);
            $careerOk = count($careerMatches) > 0;

            $status = 'NO APTO';
            $reasons = [];
            $missing = [];

            if ($degreeBlock['blocked']) {
                $reasons[] = 'Menciona bachiller o titulado.';
            }

            if (!$careerOk) {
                $missing[] = 'Carrera relacionada';
            }

            if (!$cycle['visible']) {
                $missing[] = 'Ciclo academico visible';
            } elseif (!$cycle['valid']) {
                $missing[] = 'Ciclo desde 7mo o egresado';
            }

            if ($keywordCount === 0) {
                $missing[] = 'Evidencias vinculadas al puesto';
            } elseif ($keywordCount < $minMatches) {
                $missing[] = 'Minimo de ' . $minMatches . ' evidencias';
            }

            if (!$degreeBlock['blocked'] && $careerOk && $cycle['valid'] && $keywordCount >= $minMatches) {
                $status = 'APTO';
                $reasons[] = 'Cumple ciclo, carrera relacionada y evidencias minimas.';
            } elseif (!$degreeBlock['blocked'] && $careerOk && $cycle['visible'] && !$cycle['valid']) {
                $status = 'NO APTO';
                $reasons[] = 'El ciclo detectado es menor al requerido.';
            } elseif (!$degreeBlock['blocked'] && $careerOk && $keywordCount === 0) {
                $status = 'NO APTO';
                $reasons[] = 'No presenta evidencias vinculadas al puesto.';
            } elseif (!$degreeBlock['blocked'] && $careerOk && (!$cycle['visible'] || ($keywordCount >= 1 && $keywordCount < $minMatches))) {
                $status = 'OBSERVADO';
                if (!$cycle['visible']) {
                    $reasons[] = 'Carrera relacionada, pero no se encontro ciclo academico.';
                }
                if ($keywordCount >= 1 && $keywordCount < $minMatches) {
                    $reasons[] = 'Solo tiene ' . $keywordCount . ' evidencia(s) del puesto.';
                }
            } elseif (!$degreeBlock['blocked'] && !$careerOk) {
                $status = 'NO APTO';
                $reasons[] = 'No se encontro una carrera relacionada al puesto.';
            }

            $score = $this->calculateScore($status, $cycle, $careerOk, $keywordCount, $minMatches, $degreeBlock['blocked']);

            $evaluations[] = [
                'position_index' => $index,
                'area' => $position['area'],
                'role' => $position['role'],
                'status' => $status,
                'score' => $score,
                'cycle' => $cycle,
                'degree_block' => $degreeBlock,
                'career_matches' => $careerMatches,
                'keyword_matches' => $keywordMatches,
                'keyword_count' => $keywordCount,
                'required_keyword_count' => $minMatches,
                'reasons' => $reasons,
                'missing' => $missing,
            ];
        }

        usort($evaluations, function (array $a, array $b): int {
            $rank = ['APTO' => 3, 'OBSERVADO' => 2, 'NO APTO' => 1];
            $statusDiff = ($rank[$b['status']] ?? 0) <=> ($rank[$a['status']] ?? 0);

            if ($statusDiff !== 0) {
                return $statusDiff;
            }

            return $b['score'] <=> $a['score'];
        });

        return $evaluations;
    }

    private function allCareerTerms(): array
    {
        $careers = [];

        foreach ($this->positions() as $position) {
            foreach ($position['careers'] as $career) {
                $careers[$this->normalize($career)] = $career;
            }
        }

        $careers = array_values($careers);
        usort($careers, function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });

        return $careers;
    }

    private function extractCandidateName(string $text): string
    {
        $lines = $this->readableLines($text);
        $skipTerms = [
            'curriculum',
            'curriculum vitae',
            'cv',
            'perfil',
            'resumen',
            'experiencia',
            'educacion',
            'formacion',
            'habilidades',
            'competencias',
            'datos personales',
            'contacto',
            'telefono',
            'correo',
            'email',
            'linkedin',
            'github',
            'portafolio',
        ];

        foreach (array_slice($lines, 0, 35) as $line) {
            $line = trim($line);
            $normalizedLine = $this->normalize($line);

            if ($line === '' || strlen($line) < 5 || strlen($line) > 80) {
                continue;
            }

            if (preg_match('/[@0-9]|https?:|www\.|linkedin|github/i', $line)) {
                continue;
            }

            if (in_array($normalizedLine, $skipTerms, true)) {
                continue;
            }

            foreach ($skipTerms as $term) {
                if (strpos($normalizedLine, $term . ' ') === 0) {
                    continue 2;
                }
            }

            $words = preg_split('/\s+/', $line) ?: [];
            $wordCount = count(array_filter($words));

            if ($wordCount < 2 || $wordCount > 6) {
                continue;
            }

            if (preg_match('/^[\p{L}][\p{L}\s\'.-]+$/u', $line)) {
                return $this->formatName($line);
            }
        }

        return 'No detectado';
    }

    private function extractCareerGuessFromLines(string $text): string
    {
        foreach (array_slice($this->readableLines($text), 0, 70) as $line) {
            $normalizedLine = $this->normalize($line);

            if (!preg_match('/(?:estudiante|egresad[oa]|alumno|carrera|formacion academica).{0,40}(?:de|en)\s+(.+)/u', $normalizedLine, $match)) {
                continue;
            }

            $guess = $match[1];
            $guess = preg_replace('/\b(?:[1-9]|1[0-4])\s*(?:er|ro|to|mo|vo)?\s+(?:ciclo|semestre)\s+(?:de|en)\s+/u', '', $guess) ?? $guess;
            $guess = preg_split('/(?:\.|,|;|\|| con | experiencia | conocimientos )/u', $guess)[0] ?? '';
            $guess = trim($guess);

            if (strlen($guess) >= 4 && strlen($guess) <= 70) {
                return ucfirst($guess);
            }
        }

        return 'No detectada';
    }

    private function detectExperience(string $normalizedText): array
    {
        if (preg_match('/\b(?:sin experiencia|no cuento con experiencia|no tengo experiencia|sin experiencia laboral)\b/u', $normalizedText)) {
            return [
                'has_experience' => false,
                'label' => 'No detectada',
                'matches' => [],
            ];
        }

        $terms = array_merge(
            $this->criteria['general']['experience_terms'] ?? [],
            [
                'experiencia',
                'practica',
                'practicas',
                'practicante',
                'voluntariado',
                'voluntaria',
                'voluntario',
                'proyecto universitario',
                'proyectos universitarios',
                'freelance',
                'curso',
                'cursos',
                'certificacion',
                'certificaciones',
                'pasantia',
                'asistente',
                'apoyo',
                'trabaje',
                'trabajo',
                'laboral',
                'funciones',
                'responsable de',
                'encargado de',
                'desarrollo de',
                'gestion de',
                'atencion al cliente',
            ]
        );

        $matches = $this->findMatches($normalizedText, $terms);

        return [
            'has_experience' => count($matches) > 0,
            'label' => count($matches) > 0 ? 'Si tiene experiencia/evidencias' : 'No detectada',
            'matches' => $matches,
        ];
    }

    private function readableLines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', strip_tags($text)) ?: [];
        $readable = [];

        foreach ($lines as $line) {
            $line = html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $line = preg_replace('/\s+/', ' ', $line) ?? $line;
            $line = trim($line, " \t\n\r\0\x0B-|");

            if ($line !== '') {
                $readable[] = $line;
            }
        }

        return $readable;
    }

    private function formatName(string $name): string
    {
        $name = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);

        if (function_exists('mb_strtoupper') && function_exists('mb_convert_case')) {
            $upper = mb_strtoupper($name, 'UTF-8');

            if ($name === $upper) {
                return mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
            }
        }

        return $name;
    }

    private function extractDocxText(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            $text = $this->extractDocxTextWithPowerShell($path);

            if (trim($text) !== '') {
                return [
                    'text' => $text,
                    'note' => 'Texto extraido desde DOCX con PowerShell.',
                ];
            }

            throw new RuntimeException('PHP no tiene habilitada la extension ZipArchive para leer DOCX.');
        }

        $zip = new ZipArchive();
        $opened = $zip->open($path);

        if ($opened !== true) {
            throw new RuntimeException('No se pudo abrir el DOCX.');
        }

        $parts = ['word/document.xml'];

        for ($i = 1; $i <= 6; $i++) {
            $parts[] = 'word/header' . $i . '.xml';
            $parts[] = 'word/footer' . $i . '.xml';
        }

        $text = '';

        foreach ($parts as $part) {
            $xml = $zip->getFromName($part);

            if (!is_string($xml) || $xml === '') {
                continue;
            }

            $text .= "\n" . $this->extractTextFromOfficeXml($xml);
        }

        $zip->close();

        return [
            'text' => $text,
            'note' => 'Texto extraido desde DOCX.',
        ];
    }

    private function extractDocxTextWithPowerShell(string $path): string
    {
        if (!function_exists('shell_exec') || !function_exists('iconv')) {
            return '';
        }

        $escapedPath = str_replace("'", "''", $path);
        $script = <<<POWERSHELL
[Console]::OutputEncoding = [System.Text.UTF8Encoding]::new()
\$ProgressPreference = 'SilentlyContinue'
\$WarningPreference = 'SilentlyContinue'
\$Path = '$escapedPath'
Add-Type -AssemblyName System.IO.Compression.FileSystem
\$zip = [System.IO.Compression.ZipFile]::OpenRead(\$Path)
try {
    \$parts = @('word/document.xml')
    1..6 | ForEach-Object {
        \$parts += "word/header\$_.xml"
        \$parts += "word/footer\$_.xml"
    }
    foreach (\$part in \$parts) {
        \$entry = \$zip.GetEntry(\$part)
        if (\$null -eq \$entry) { continue }
        \$reader = [System.IO.StreamReader]::new(\$entry.Open())
        try { \$xmlText = \$reader.ReadToEnd() } finally { \$reader.Close() }
        \$xml = [xml]\$xmlText
        \$nsm = [System.Xml.XmlNamespaceManager]::new(\$xml.NameTable)
        \$nsm.AddNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main')
        \$xml.SelectNodes('//w:p', \$nsm) | ForEach-Object {
            ((\$_.SelectNodes('.//w:t', \$nsm) | ForEach-Object { \$_.InnerText }) -join ' ')
        }
    }
} finally {
    \$zip.Dispose()
}
POWERSHELL;

        $encoded = @iconv('UTF-8', 'UTF-16LE', $script);

        if (!is_string($encoded)) {
            return '';
        }

        $command = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' . escapeshellarg(base64_encode($encoded)) . ' 2>NUL';
        $output = @shell_exec($command);

        return is_string($output) ? $output : '';
    }

    private function extractTextFromOfficeXml(string $xml): string
    {
        if (class_exists('DOMDocument') && class_exists('DOMXPath')) {
            $document = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $loaded = $document->loadXML($xml);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            if ($loaded) {
                $xpath = new DOMXPath($document);
                $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                $nodes = $xpath->query('//w:t | //w:tab | //w:br');
                $pieces = [];

                foreach ($nodes as $node) {
                    if ($node->localName === 'tab' || $node->localName === 'br') {
                        $pieces[] = ' ';
                    } else {
                        $pieces[] = $node->nodeValue;
                    }
                }

                return implode(' ', $pieces);
            }
        }

        $xml = preg_replace('/<w:(tab|br)[^>]*\/>/i', ' ', $xml);
        $xml = preg_replace('/<\/w:p>/i', "\n", $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function extractPdfText(string $path): array
    {
        $externalText = $this->extractPdfWithPdftotext($path);

        if ($this->hasUsableExtractedText($externalText)) {
            return [
                'text' => $externalText,
                'note' => 'Texto extraido con pdftotext.',
            ];
        }

        $content = file_get_contents($path);

        if (!is_string($content) || $content === '') {
            return [
                'text' => '',
                'note' => 'No se pudo leer el PDF.',
            ];
        }

        $decodedStreams = $this->decodePdfStreams($content);
        $text = trim($this->extractPdfStrings($content . "\n" . $decodedStreams));

        if ($this->hasUsableExtractedText($text)) {
            return [
                'text' => $text,
                'note' => 'Texto extraido con lectura basica de PDF.',
            ];
        }

        $ocrText = $this->extractPdfWithOcr($path);

        if ($this->hasUsableExtractedText($ocrText)) {
            return [
                'text' => $ocrText,
                'note' => 'PDF procesado automaticamente con OCR.',
            ];
        }

        $convertedText = $this->extractPdfWithLibreOfficeConversion($path);

        if ($this->hasUsableExtractedText($convertedText)) {
            return [
                'text' => $convertedText,
                'note' => 'PDF convertido internamente a DOCX/TXT con LibreOffice y texto extraido.',
            ];
        }

        return [
            'text' => '',
            'note' => 'No se pudo extraer texto util del PDF. Instala Tesseract + Poppler para OCR automatico o sube DOCX/TXT.',
        ];
    }

    private function extractPdfWithOcr(string $path): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }

        $tesseract = $this->findTesseractBinary();
        $pdftoppm = $this->findPdftoppmBinary();

        if ($tesseract === '' || $pdftoppm === '') {
            return '';
        }

        $conversionDirectory = dirname($path) . DIRECTORY_SEPARATOR . '_converted';

        if (!is_dir($conversionDirectory) && !mkdir($conversionDirectory, 0775, true)) {
            return '';
        }

        try {
            $token = bin2hex(random_bytes(6));
        } catch (Throwable $exception) {
            $token = uniqid('', true);
        }

        $prefix = $conversionDirectory . DIRECTORY_SEPARATOR . $token . '_page';
        $text = '';

        $renderCommand = escapeshellarg($pdftoppm) . ' -r 220 -png -f 1 -l 8 ' . escapeshellarg($path) . ' ' . escapeshellarg($prefix) . ' 2>NUL';
        @shell_exec($renderCommand);

        $images = glob($prefix . '-*.png') ?: [];
        sort($images, SORT_NATURAL);
        $languageArguments = $this->ocrLanguageArguments();

        foreach ($images as $image) {
            $ocrCommand = escapeshellarg($tesseract) . ' ' . escapeshellarg($image) . ' stdout ' . $languageArguments . ' --psm 6 2>NUL';
            $pageText = @shell_exec($ocrCommand);

            if ($languageArguments !== '' && (!is_string($pageText) || trim($pageText) === '')) {
                $ocrCommand = escapeshellarg($tesseract) . ' ' . escapeshellarg($image) . ' stdout --psm 6 2>NUL';
                $pageText = @shell_exec($ocrCommand);
            }

            if (is_string($pageText)) {
                $text .= "\n" . $pageText;
            }

            @unlink($image);
        }

        return is_string($text) ? $text : '';
    }

    private function ocrLanguageArguments(): string
    {
        $localTessdata = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'tessdata';
        $localSpanish = $localTessdata . DIRECTORY_SEPARATOR . 'spa.traineddata';

        if (is_file($localSpanish)) {
            return '--tessdata-dir ' . escapeshellarg($localTessdata) . ' -l spa';
        }

        return '-l eng';
    }

    private function extractPdfWithLibreOfficeConversion(string $path): string
    {
        $binary = $this->findLibreOfficeBinary();

        if ($binary === '') {
            return '';
        }

        $conversionDirectory = dirname($path) . DIRECTORY_SEPARATOR . '_converted';

        if (!is_dir($conversionDirectory) && !mkdir($conversionDirectory, 0775, true)) {
            return '';
        }

        try {
            $token = bin2hex(random_bytes(6));
        } catch (Throwable $exception) {
            $token = uniqid('', true);
        }

        $inputPdf = $conversionDirectory . DIRECTORY_SEPARATOR . $token . '.pdf';
        $docxPath = $conversionDirectory . DIRECTORY_SEPARATOR . $token . '.docx';
        $txtPath = $conversionDirectory . DIRECTORY_SEPARATOR . $token . '.txt';
        $text = '';

        if (!copy($path, $inputPdf)) {
            return '';
        }

        try {
            $command = escapeshellarg($binary) . ' --headless --convert-to docx --outdir ' . escapeshellarg($conversionDirectory) . ' ' . escapeshellarg($inputPdf) . ' 2>NUL';
            @shell_exec($command);

            if (is_file($docxPath)) {
                try {
                    $docx = $this->extractDocxText($docxPath);
                    $text = $docx['text'];
                } catch (Throwable $exception) {
                    $text = '';
                }
            }

            if (!$this->hasUsableExtractedText($text)) {
                $command = escapeshellarg($binary) . ' --headless --convert-to txt --outdir ' . escapeshellarg($conversionDirectory) . ' ' . escapeshellarg($inputPdf) . ' 2>NUL';
                @shell_exec($command);
                $text = is_file($txtPath) ? (string) file_get_contents($txtPath) : '';
            }
        } finally {
            foreach ([$inputPdf, $docxPath, $txtPath] as $temporaryFile) {
                if (is_file($temporaryFile)) {
                    @unlink($temporaryFile);
                }
            }
        }

        return $text;
    }

    private function findLibreOfficeBinary(): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $command = $isWindows ? 'where soffice 2>NUL' : 'command -v soffice 2>/dev/null';
        $output = @shell_exec($command);

        if (is_string($output) && trim($output) !== '') {
            $lines = preg_split('/\r\n|\r|\n/', trim($output));
            $binary = trim((string) ($lines[0] ?? ''));

            if ($binary !== '') {
                return $binary;
            }
        }

        $candidates = $isWindows
            ? [
                'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
                'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            ]
            : [
                '/usr/bin/soffice',
                '/usr/local/bin/soffice',
            ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function findTesseractBinary(): string
    {
        $binary = $this->findBinary('tesseract');

        if ($binary !== '') {
            return $binary;
        }

        $candidates = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'
            ? [
                'C:\\Program Files\\Tesseract-OCR\\tesseract.exe',
                'C:\\Program Files (x86)\\Tesseract-OCR\\tesseract.exe',
            ]
            : [
                '/usr/bin/tesseract',
                '/usr/local/bin/tesseract',
            ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function findPdftoppmBinary(): string
    {
        $binary = $this->findBinary('pdftoppm');

        if ($binary !== '') {
            return $binary;
        }

        $popplerBinary = $this->findPopplerBinary('pdftoppm.exe');

        if ($popplerBinary !== '') {
            return $popplerBinary;
        }

        $candidates = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'
            ? [
                'C:\\Program Files\\poppler\\Library\\bin\\pdftoppm.exe',
                'C:\\Program Files\\Poppler\\Library\\bin\\pdftoppm.exe',
                'C:\\poppler\\Library\\bin\\pdftoppm.exe',
                'C:\\poppler\\bin\\pdftoppm.exe',
            ]
            : [
                '/usr/bin/pdftoppm',
                '/usr/local/bin/pdftoppm',
            ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function findPopplerBinary(string $binaryName): string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
            return '';
        }

        $localAppData = getenv('LOCALAPPDATA');

        if (!is_string($localAppData) || $localAppData === '') {
            return '';
        }

        $pattern = $localAppData . '\\Microsoft\\WinGet\\Packages\\oschwartz10612.Poppler_*\\poppler-*\\Library\\bin\\' . $binaryName;
        $matches = glob($pattern) ?: [];

        rsort($matches, SORT_NATURAL);

        foreach ($matches as $match) {
            if (is_file($match)) {
                return $match;
            }
        }

        return '';
    }

    private function findBinary(string $name): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $command = $isWindows ? 'where ' . preg_replace('/[^A-Za-z0-9_.-]/', '', $name) . ' 2>NUL' : 'command -v ' . escapeshellarg($name) . ' 2>/dev/null';
        $output = @shell_exec($command);

        if (!is_string($output) || trim($output) === '') {
            return '';
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($output));
        $binary = trim((string) ($lines[0] ?? ''));

        return $binary !== '' ? $binary : '';
    }

    private function hasUsableExtractedText(string $text): bool
    {
        $text = trim($text);

        if (strlen($text) < 20) {
            return false;
        }

        $controlCount = preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text, $controls);

        if ($controlCount !== false && $controlCount > 0 && ($controlCount / max(1, strlen($text))) > 0.02) {
            return false;
        }

        $letterCount = @preg_match_all('/\p{L}/u', $text, $letters);

        if ($letterCount === false) {
            return false;
        }

        return count($letters[0] ?? []) >= 12;
    }

    private function extractPdfWithPdftotext(string $path): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }

        $binary = $this->findPdftotextBinary();

        if ($binary === '') {
            return '';
        }

        $command = escapeshellarg($binary) . ' -layout ' . escapeshellarg($path) . ' - 2>NUL';
        $output = @shell_exec($command);

        return is_string($output) ? $output : '';
    }

    private function findPdftotextBinary(): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $command = $isWindows ? 'where pdftotext 2>NUL' : 'command -v pdftotext 2>/dev/null';
        $output = @shell_exec($command);

        if (!is_string($output) || trim($output) === '') {
            return $this->findPopplerBinary('pdftotext.exe');
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($output));
        $binary = $lines[0] ?? '';

        return is_string($binary) ? trim($binary) : '';
    }

    private function decodePdfStreams(string $content): string
    {
        if (!function_exists('gzuncompress') && !function_exists('gzinflate')) {
            return '';
        }

        preg_match_all('/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $content, $matches, PREG_SET_ORDER);
        $decoded = '';

        foreach ($matches as $match) {
            $dictionary = $match[1] ?? '';
            $stream = $match[2] ?? '';

            if (stripos($dictionary, 'FlateDecode') === false) {
                continue;
            }

            $stream = trim($stream);
            $inflated = @gzuncompress($stream);

            if (!is_string($inflated) && function_exists('gzinflate')) {
                $inflated = @gzinflate($stream);
            }

            if (is_string($inflated)) {
                $decoded .= "\n" . $inflated;
            }
        }

        return $decoded;
    }

    private function extractPdfStrings(string $content): string
    {
        $pieces = [];

        preg_match_all('/\((?:\\\\.|[^\\\\()])*\)\s*Tj/s', $content, $directMatches);

        foreach ($directMatches[0] ?? [] as $chunk) {
            if (preg_match('/\((?:\\\\.|[^\\\\()])*\)/s', $chunk, $literal)) {
                $pieces[] = $this->decodePdfLiteral($literal[0]);
            }
        }

        preg_match_all('/\[(.*?)\]\s*TJ/s', $content, $arrayMatches);

        foreach ($arrayMatches[1] ?? [] as $arrayContent) {
            preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $arrayContent, $strings);

            foreach ($strings[0] ?? [] as $literal) {
                $pieces[] = $this->decodePdfLiteral($literal);
            }

            $pieces[] = "\n";
        }

        return preg_replace('/\s+/', ' ', implode(' ', $pieces)) ?? '';
    }

    private function decodePdfLiteral(string $literal): string
    {
        $value = substr($literal, 1, -1);
        $value = preg_replace('/\\\\\r?\n/', '', $value) ?? $value;

        $value = preg_replace_callback('/\\\\([0-7]{1,3})/', function (array $match): string {
            return chr(octdec($match[1]));
        }, $value) ?? $value;

        $replacements = [
            '\\n' => "\n",
            '\\r' => "\r",
            '\\t' => "\t",
            '\\b' => "\b",
            '\\f' => "\f",
            '\\(' => '(',
            '\\)' => ')',
            '\\\\' => '\\',
        ];

        $value = strtr($value, $replacements);

        if (substr($value, 0, 2) === "\xFE\xFF" && function_exists('iconv')) {
            $converted = @iconv('UTF-16BE', 'UTF-8//IGNORE', substr($value, 2));

            if (is_string($converted)) {
                return $converted;
            }
        }

        if (!$this->isUtf8($value) && function_exists('iconv')) {
            $converted = @iconv('Windows-1252', 'UTF-8//IGNORE', $value);

            if (is_string($converted)) {
                return $converted;
            }
        }

        return $value;
    }

    private function detectCycle(string $normalizedText): array
    {
        if (preg_match('/\begresad[oa]s?\b/', $normalizedText)) {
            return [
                'visible' => true,
                'valid' => true,
                'label' => 'Egresado/a',
                'value' => null,
            ];
        }

        if (preg_match('/\bultim[oa]s?\s+(ciclo|semestre)s?\b/', $normalizedText)) {
            return [
                'visible' => true,
                'valid' => true,
                'label' => 'Ultimo ciclo',
                'value' => null,
            ];
        }

        $numericPatterns = [
            '/\b([1-9]|1[0-4])\s*(?:er|ro|to|mo|vo|°|º)?\s+(?:ciclo|semestre)\b/',
            '/\b(?:ciclo|semestre)\s*([1-9]|1[0-4])\b/',
        ];

        foreach ($numericPatterns as $pattern) {
            if (preg_match($pattern, $normalizedText, $match)) {
                $value = (int) $match[1];

                return [
                    'visible' => true,
                    'valid' => $value >= (int) $this->criteria['general']['minimum_cycle'],
                    'label' => $value . ' ciclo/semestre',
                    'value' => $value,
                ];
            }
        }

        $wordCycles = [
            'primer' => 1,
            'primero' => 1,
            'segundo' => 2,
            'tercer' => 3,
            'tercero' => 3,
            'cuarto' => 4,
            'quinto' => 5,
            'sexto' => 6,
            'septimo' => 7,
            'setimo' => 7,
            'octavo' => 8,
            'noveno' => 9,
            'decimo' => 10,
            'decimo primero' => 11,
            'decimo segundo' => 12,
        ];

        uasort($wordCycles, function (int $a, int $b): int {
            return $b <=> $a;
        });

        foreach ($wordCycles as $word => $value) {
            if (preg_match('/\b' . preg_quote($word, '/') . '\s+(?:ciclo|semestre)\b/', $normalizedText)) {
                return [
                    'visible' => true,
                    'valid' => $value >= (int) $this->criteria['general']['minimum_cycle'],
                    'label' => ucfirst($word) . ' ciclo/semestre',
                    'value' => $value,
                ];
            }
        }

        return [
            'visible' => false,
            'valid' => false,
            'label' => 'No visible',
            'value' => null,
        ];
    }

    private function detectDisallowedDegree(string $normalizedText): array
    {
        $blockedTerms = [];

        if (
            preg_match('/\btitulad[oa]s?\b/', $normalizedText)
            || preg_match('/\btitulo profesional\b/', $normalizedText)
            || preg_match('/\blicenciad[oa]s?\b/', $normalizedText)
        ) {
            $blockedTerms[] = 'titulado/a';
        }

        if (
            preg_match('/\bbachiller(?:es)?\b/', $normalizedText)
            || preg_match('/\bgrado de bachiller\b/', $normalizedText)
        ) {
            $blockedTerms[] = 'bachiller';
        }

        return [
            'blocked' => count($blockedTerms) > 0,
            'terms' => array_values(array_unique($blockedTerms)),
        ];
    }

    private function findMatches(string $normalizedText, array $terms): array
    {
        $matches = [];

        foreach ($terms as $term) {
            if ($this->containsTerm($normalizedText, $term)) {
                $matches[] = $term;
            }
        }

        return array_values(array_unique($matches));
    }

    private function containsTerm(string $normalizedText, string $term): bool
    {
        $normalizedTerm = $this->normalize($term);

        if ($normalizedTerm === '') {
            return false;
        }

        if (strpos($normalizedTerm, ' ') !== false) {
            return strpos($normalizedText, $normalizedTerm) !== false;
        }

        return (bool) preg_match('/(?<![a-z0-9])' . preg_quote($normalizedTerm, '/') . '(?![a-z0-9])/i', $normalizedText);
    }

    private function calculateScore(string $status, array $cycle, bool $careerOk, int $keywordCount, int $minMatches, bool $blocked): int
    {
        if ($blocked) {
            return 0;
        }

        $score = 0;

        if ($cycle['valid']) {
            $score += 25;
        } elseif ($cycle['visible']) {
            $score += 8;
        }

        if ($careerOk) {
            $score += 35;
        }

        if ($keywordCount > 0) {
            $score += min(40, (int) round(($keywordCount / max(1, $minMatches)) * 40));
        }

        if ($careerOk || $cycle['visible'] || $keywordCount > 0) {
            $score = max($score, 40);
        }

        if ($keywordCount >= $minMatches || ($careerOk && $keywordCount > 0)) {
            $score = max($score, 50);
        }

        if ($careerOk && $keywordCount >= $minMatches) {
            $score = max($score, 70);
        }

        if ($cycle['valid'] && $careerOk && $keywordCount >= $minMatches) {
            $score = max($score, 90);
        }

        if ($status === 'NO APTO') {
            $score = min($score, 70);
        }

        if ($status === 'OBSERVADO') {
            $score = min(max($score, 50), 85);
        }

        return max(0, min(100, $score));
    }

    private function normalize(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (function_exists('mb_strtolower')) {
            $value = mb_strtolower($value, 'UTF-8');
        } else {
            $value = strtolower($value);
        }

        $value = strtr($value, [
            'á' => 'a',
            'à' => 'a',
            'ä' => 'a',
            'â' => 'a',
            'Á' => 'a',
            'é' => 'e',
            'è' => 'e',
            'ë' => 'e',
            'ê' => 'e',
            'É' => 'e',
            'í' => 'i',
            'ì' => 'i',
            'ï' => 'i',
            'î' => 'i',
            'Í' => 'i',
            'ó' => 'o',
            'ò' => 'o',
            'ö' => 'o',
            'ô' => 'o',
            'Ó' => 'o',
            'ú' => 'u',
            'ù' => 'u',
            'ü' => 'u',
            'û' => 'u',
            'Ú' => 'u',
            'ñ' => 'n',
            'Ñ' => 'n',
        ]);

        $value = preg_replace('/[^\p{L}\p{N}\+#.]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }
}
