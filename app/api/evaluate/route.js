import { execFile, execFileSync } from 'node:child_process';
import { promises as fs } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import mammoth from 'mammoth';
import { criteria } from '../../../lib/criteria';
import { evaluateCvText, parseKeywordInput } from '../../../lib/cvFilter';

export const runtime = 'nodejs';
export const maxDuration = 180;

export async function GET() {
  return Response.json({
    positions: criteria.positions,
    general: criteria.general
  });
}

export async function POST(request) {
  const formData = await request.formData();
  const files = [...formData.getAll('cvs'), ...formData.getAll('cvs[]')]
    .filter((file) => file && typeof file === 'object' && file.name);
  const selectedPositionRaw = String(formData.get('position') || 'all');
  const positionIndex = selectedPositionRaw === 'all' ? null : Number(selectedPositionRaw);
  const minMatches = Math.max(1, Math.min(10, Number(formData.get('minMatches') || criteria.general.minKeywordMatches)));
  const customKeywords = parseKeywordInput(String(formData.get('customKeywords') || ''));

  if (files.length === 0) {
    return Response.json({ error: 'Sube al menos un CV.' }, { status: 400 });
  }

  const results = [];

  for (const file of files) {
    const result = {
      originalName: file.name,
      error: '',
      note: '',
      textLength: 0,
      profile: null,
      customKeywordChecks: [],
      searchText: '',
      evaluations: []
    };

    try {
      validateFile(file);
      const extension = extensionFromName(file.name);
      const buffer = Buffer.from(await file.arrayBuffer());
      const extracted = await extractTextFromBuffer(buffer, extension);
      const text = extracted.text.trim();

      if (text.length < 20) {
        throw new Error('No se extrajo texto suficiente. Si el PDF es escaneado, instala Tesseract + Poppler o sube DOCX/TXT. En Vercel este paso requiere un servicio externo o un entorno con OCR instalado.');
      }

      const evaluation = evaluateCvText(text, Number.isInteger(positionIndex) ? positionIndex : null, minMatches, customKeywords);

      result.note = extracted.note;
      result.textLength = text.length;
      result.profile = evaluation.profile;
      result.customKeywordChecks = evaluation.customKeywordChecks;
      result.searchText = evaluation.searchText;
      result.evaluations = evaluation.evaluations;
    } catch (error) {
      result.error = error instanceof Error ? error.message : 'No se pudo procesar el archivo.';
    }

    results.push(result);
  }

  return Response.json({ results });
}

function validateFile(file) {
  const extension = extensionFromName(file.name);

  if (!criteria.general.allowedExtensions.includes(extension)) {
    throw new Error('Formato no permitido. Usa DOCX, PDF o TXT.');
  }

  const maxBytes = criteria.general.maxUploadMb * 1024 * 1024;

  if (file.size > maxBytes) {
    throw new Error(`El archivo supera el maximo de ${criteria.general.maxUploadMb} MB.`);
  }
}

async function extractTextFromBuffer(buffer, extension) {
  if (extension === 'txt') {
    return {
      text: new TextDecoder('utf-8').decode(buffer),
      note: 'Texto leido desde TXT.'
    };
  }

  if (extension === 'docx') {
    const extracted = await mammoth.extractRawText({ buffer });

    return {
      text: extracted.value || '',
      note: 'Texto extraido desde DOCX.'
    };
  }

  if (extension === 'pdf') {
    const pdfParse = await loadPdfParser();
    const extracted = await pdfParse(buffer);
    const text = String(extracted.text || '').trim();

    if (text.length >= 20) {
      return {
        text,
        note: 'Texto extraido desde PDF.'
      };
    }

    const ocrText = await tryExternalOcr(buffer);

    return {
      text: ocrText,
      note: ocrText ? 'Texto extraido mediante OCR externo (Tesseract + Poppler).' : 'No se pudo extraer texto util del PDF. Instala Tesseract + Poppler o sube DOCX/TXT.'
    };
  }

  throw new Error('Formato no compatible.');
}

async function loadPdfParser() {
  const module = await import('pdf-parse');
  return module.default || module;
}

async function tryExternalOcr(buffer) {
  const tesseract = resolveBinary('tesseract', 'OCR_TESSERACT_BIN');
  const pdftoppm = resolveBinary('pdftoppm', 'OCR_PDFTOPPM_BIN');

  if (!tesseract || !pdftoppm) {
    return '';
  }

  const tempDir = await fs.mkdtemp(path.join(os.tmpdir(), 'cv-ocr-'));
  const inputPdf = path.join(tempDir, 'input.pdf');
  const outputPrefix = path.join(tempDir, 'page');

  try {
    await fs.writeFile(inputPdf, buffer);
    await runCommand(pdftoppm, ['-r', '220', '-png', '-f', '1', '-l', '8', inputPdf, outputPrefix]);

    const files = await fs.readdir(tempDir);
    const imageFiles = files.filter((file) => file.startsWith('page') && file.toLowerCase().endsWith('.png')).sort();
    const chunks = [];

    for (const imageFile of imageFiles) {
      const imagePath = path.join(tempDir, imageFile);
      const output = await runCommand(tesseract, [imagePath, 'stdout', '--psm', '6']);

      if (output && output.trim()) {
        chunks.push(output.trim());
      }
    }

    return chunks.join('\n\n').trim();
  } catch {
    return '';
  } finally {
    try {
      await fs.rm(tempDir, { recursive: true, force: true });
    } catch {
      // Ignore cleanup errors.
    }
  }
}

function resolveBinary(command, envName) {
  const explicit = process.env[envName] || process.env[envName.toUpperCase()];

  if (explicit) {
    return explicit;
  }

  try {
    const output = execFileSync(process.platform === 'win32' ? 'where' : 'which', [command], { stdio: ['ignore', 'pipe', 'ignore'] });
    return String(output).split(/\r?\n/).find(Boolean) || '';
  } catch {
    return '';
  }
}

function runCommand(command, args) {
  return new Promise((resolve, reject) => {
    execFile(command, args, { maxBuffer: 1024 * 1024 * 20 }, (error, stdout, stderr) => {
      if (error) {
        reject(new Error(stderr || error.message));
        return;
      }

      resolve(stdout || '');
    });
  });
}

function extensionFromName(name) {
  return String(name || '').split('.').pop().toLowerCase();
}
