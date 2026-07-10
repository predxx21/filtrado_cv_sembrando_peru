import mammoth from 'mammoth';
import { criteria } from '../../../lib/criteria';
import { evaluateCvText, parseKeywordInput } from '../../../lib/cvFilter';

export const runtime = 'nodejs';
export const maxDuration = 30;

export async function GET() {
  return Response.json({
    positions: criteria.positions,
    general: criteria.general
  });
}

export async function POST(request) {
  const formData = await request.formData();
  const files = formData.getAll('cvs').filter((file) => file && typeof file === 'object' && file.name);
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
        throw new Error('No se extrajo texto suficiente. En Vercel usa PDF con texto seleccionable, DOCX o TXT. Para PDF escaneado se necesita OCR externo.');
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

    return {
      text: extracted.text || '',
      note: 'Texto extraido desde PDF.'
    };
  }

  throw new Error('Formato no compatible.');
}

async function loadPdfParser() {
  const module = await import('pdf-parse');
  return module.default || module;
}

function extensionFromName(name) {
  return String(name || '').split('.').pop().toLowerCase();
}
