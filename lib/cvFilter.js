import { criteria } from './criteria';

export function parseKeywordInput(value) {
  const seen = new Set();

  return String(value || '')
    .split(/[\r\n,;]+/)
    .map((item) => item.trim())
    .filter((item) => {
      const key = normalize(item);

      if (!key || seen.has(key)) {
        return false;
      }

      seen.add(key);
      return true;
    });
}

export function positionsByArea() {
  return criteria.positions.reduce((groups, position, index) => {
    if (!groups[position.area]) {
      groups[position.area] = [];
    }

    groups[position.area].push({ ...position, index });
    return groups;
  }, {});
}

export function evaluateCvText(text, positionIndex, minMatches, customKeywords = []) {
  const evaluations = evaluateText(text, positionIndex, minMatches);
  const profile = extractProfile(text);

  return {
    profile,
    customKeywordChecks: auditKeywords(text, customKeywords),
    searchText: searchableText(text),
    evaluations
  };
}

export function extractProfile(text) {
  const normalizedText = normalize(text);
  const careerMatches = findMatches(normalizedText, allCareerTerms());
  const cycle = detectCycle(normalizedText);
  const degreeBlock = detectDisallowedDegree(normalizedText);
  const experience = detectExperience(normalizedText);

  return {
    name: extractCandidateName(text),
    cycle,
    careers: careerMatches,
    careerLabel: careerMatches.length > 0 ? careerMatches.join(', ') : extractCareerGuessFromLines(text),
    experience,
    degreeBlock
  };
}

export function evaluateText(text, positionIndex, minMatches) {
  const normalizedText = normalize(text);
  let positions = criteria.positions.map((position, index) => ({ ...position, index }));

  if (positionIndex !== null && positionIndex !== undefined && positions[positionIndex]) {
    positions = [{ ...positions[positionIndex] }];
  }

  const cycle = detectCycle(normalizedText);
  const degreeBlock = detectDisallowedDegree(normalizedText);
  const requiredMatches = Math.max(1, Math.min(10, Number(minMatches) || criteria.general.minKeywordMatches));

  const evaluations = positions.map((position) => {
    const careerMatches = findMatches(normalizedText, position.careers);
    const keywordMatches = findMatches(normalizedText, position.keywords);
    const keywordCount = keywordMatches.length;
    const careerOk = careerMatches.length > 0;
    const reasons = [];
    const missing = [];
    let status = 'NO APTO';

    if (degreeBlock.blocked) {
      reasons.push('Menciona bachiller o titulado.');
    }

    if (!careerOk) {
      missing.push('Carrera relacionada');
    }

    if (!cycle.visible) {
      missing.push('Ciclo academico visible');
    } else if (!cycle.valid) {
      missing.push('Ciclo desde 7mo o egresado');
    }

    if (keywordCount === 0) {
      missing.push('Evidencias vinculadas al puesto');
    } else if (keywordCount < requiredMatches) {
      missing.push(`Minimo de ${requiredMatches} evidencias`);
    }

    if (!degreeBlock.blocked && careerOk && cycle.valid && keywordCount >= requiredMatches) {
      status = 'APTO';
      reasons.push('Cumple ciclo, carrera relacionada y evidencias minimas.');
    } else if (!degreeBlock.blocked && careerOk && cycle.visible && !cycle.valid) {
      status = 'NO APTO';
      reasons.push('El ciclo detectado es menor al requerido.');
    } else if (!degreeBlock.blocked && careerOk && keywordCount === 0) {
      status = 'NO APTO';
      reasons.push('No presenta evidencias vinculadas al puesto.');
    } else if (!degreeBlock.blocked && careerOk && (!cycle.visible || (keywordCount >= 1 && keywordCount < requiredMatches))) {
      status = 'OBSERVADO';

      if (!cycle.visible) {
        reasons.push('Carrera relacionada, pero no se encontro ciclo academico.');
      }

      if (keywordCount >= 1 && keywordCount < requiredMatches) {
        reasons.push(`Solo tiene ${keywordCount} evidencia(s) del puesto.`);
      }
    } else if (!degreeBlock.blocked && !careerOk) {
      status = 'NO APTO';
      reasons.push('No se encontro una carrera relacionada al puesto.');
    }

    return {
      positionIndex: position.index,
      area: position.area,
      role: position.role,
      status,
      score: calculateScore(status, cycle, careerOk, keywordCount, requiredMatches, degreeBlock.blocked),
      cycle,
      degreeBlock,
      careerMatches,
      keywordMatches,
      keywordCount,
      requiredKeywordCount: requiredMatches,
      reasons,
      missing
    };
  });

  const rank = { APTO: 3, OBSERVADO: 2, 'NO APTO': 1 };

  return evaluations.sort((a, b) => {
    const statusDiff = (rank[b.status] || 0) - (rank[a.status] || 0);
    return statusDiff || b.score - a.score;
  });
}

export function auditKeywords(text, keywords) {
  const normalizedText = normalize(text);
  const seen = new Set();
  const results = [];

  keywords.forEach((keyword) => {
    const term = String(keyword || '').trim();
    const key = normalize(term);

    if (!term || !key || seen.has(key)) {
      return;
    }

    seen.add(key);
    results.push({ term, matches: containsTerm(normalizedText, term) });
  });

  return results;
}

export function searchableText(text) {
  return normalize(text).slice(0, 120000);
}

export function normalize(value) {
  return String(value || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^\p{L}\p{N}+#.]+/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function allCareerTerms() {
  const careers = new Map();

  criteria.positions.forEach((position) => {
    position.careers.forEach((career) => {
      careers.set(normalize(career), career);
    });
  });

  return Array.from(careers.values()).sort((a, b) => b.length - a.length);
}

function detectCycle(normalizedText) {
  if (/\begresad[oa]s?\b/.test(normalizedText)) {
    return { visible: true, valid: true, label: 'Egresado/a', value: null };
  }

  if (/\bultim[oa]s?\s+(ciclo|semestre)s?\b/.test(normalizedText)) {
    return { visible: true, valid: true, label: 'Ultimo ciclo', value: null };
  }

  const patterns = [
    /\b([1-9]|1[0-4])\s*(?:er|ro|to|mo|vo|°|º)?\s+(?:ciclo|semestre)\b/,
    /\b(?:ciclo|semestre)\s*([1-9]|1[0-4])\b/
  ];

  for (const pattern of patterns) {
    const match = normalizedText.match(pattern);

    if (match) {
      const value = Number(match[1]);
      return {
        visible: true,
        valid: value >= criteria.general.minimumCycle,
        label: `${value} ciclo/semestre`,
        value
      };
    }
  }

  const wordCycles = [
    ['decimo segundo', 12],
    ['decimo primero', 11],
    ['decimo', 10],
    ['noveno', 9],
    ['octavo', 8],
    ['septimo', 7],
    ['setimo', 7],
    ['sexto', 6],
    ['quinto', 5],
    ['cuarto', 4],
    ['tercero', 3],
    ['tercer', 3],
    ['segundo', 2],
    ['primero', 1],
    ['primer', 1]
  ];

  for (const [word, value] of wordCycles) {
    if (new RegExp(`\\b${escapeRegExp(word)}\\s+(?:ciclo|semestre)\\b`).test(normalizedText)) {
      return {
        visible: true,
        valid: value >= criteria.general.minimumCycle,
        label: `${capitalize(word)} ciclo/semestre`,
        value
      };
    }
  }

  return { visible: false, valid: false, label: 'No visible', value: null };
}

function detectDisallowedDegree(normalizedText) {
  const terms = [];

  if (/\btitulad[oa]s?\b/.test(normalizedText) || /\btitulo profesional\b/.test(normalizedText) || /\blicenciad[oa]s?\b/.test(normalizedText)) {
    terms.push('titulado/a');
  }

  if (/\bbachiller(?:es)?\b/.test(normalizedText) || /\bgrado de bachiller\b/.test(normalizedText)) {
    terms.push('bachiller');
  }

  return { blocked: terms.length > 0, terms: Array.from(new Set(terms)) };
}

function detectExperience(normalizedText) {
  if (/\b(?:sin experiencia|no cuento con experiencia|no tengo experiencia|sin experiencia laboral)\b/.test(normalizedText)) {
    return { hasExperience: false, label: 'No detectada', matches: [] };
  }

  const terms = [
    ...criteria.general.experienceTerms,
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
    'atencion al cliente'
  ];
  const matches = findMatches(normalizedText, terms);

  return {
    hasExperience: matches.length > 0,
    label: matches.length > 0 ? 'Si tiene experiencia/evidencias' : 'No detectada',
    matches
  };
}

function extractCandidateName(text) {
  const skipTerms = new Set([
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
    'portafolio'
  ]);

  for (const line of readableLines(text).slice(0, 35)) {
    const normalizedLine = normalize(line);
    const words = line.split(/\s+/).filter(Boolean);

    if (line.length < 5 || line.length > 80 || words.length < 2 || words.length > 6) {
      continue;
    }

    if (/[@0-9]|https?:|www\.|linkedin|github/i.test(line)) {
      continue;
    }

    if (skipTerms.has(normalizedLine) || Array.from(skipTerms).some((term) => normalizedLine.startsWith(`${term} `))) {
      continue;
    }

    if (/^[\p{L}][\p{L}\s'.-]+$/u.test(line)) {
      return formatName(line);
    }
  }

  return 'No detectado';
}

function extractCareerGuessFromLines(text) {
  for (const line of readableLines(text).slice(0, 70)) {
    const normalizedLine = normalize(line);
    const match = normalizedLine.match(/(?:estudiante|egresad[oa]|alumno|carrera|formacion academica).{0,40}(?:de|en)\s+(.+)/u);

    if (!match) {
      continue;
    }

    let guess = match[1].replace(/\b(?:[1-9]|1[0-4])\s*(?:er|ro|to|mo|vo)?\s+(?:ciclo|semestre)\s+(?:de|en)\s+/u, '');
    guess = (guess.split(/(?:\.|,|;|\|| con | experiencia | conocimientos )/u)[0] || '').trim();

    if (guess.length >= 4 && guess.length <= 70) {
      return capitalize(guess);
    }
  }

  return 'No detectada';
}

function readableLines(text) {
  return String(text || '')
    .split(/\r\n|\r|\n/)
    .map((line) => line.replace(/\s+/g, ' ').replace(/^[\s-|]+|[\s-|]+$/g, '').trim())
    .filter(Boolean);
}

function findMatches(normalizedText, terms) {
  return Array.from(new Set(terms.filter((term) => containsTerm(normalizedText, term))));
}

function containsTerm(normalizedText, term) {
  const normalizedTerm = normalize(term);

  if (!normalizedTerm) {
    return false;
  }

  if (normalizedTerm.includes(' ')) {
    return normalizedText.includes(normalizedTerm);
  }

  return new RegExp(`(?<![a-z0-9])${escapeRegExp(normalizedTerm)}(?![a-z0-9])`, 'i').test(normalizedText);
}

function calculateScore(status, cycle, careerOk, keywordCount, minMatches, blocked) {
  if (blocked) {
    return 0;
  }

  let score = 0;

  if (cycle.valid) {
    score += 25;
  } else if (cycle.visible) {
    score += 8;
  }

  if (careerOk) {
    score += 35;
  }

  if (keywordCount > 0) {
    score += Math.min(40, Math.round((keywordCount / Math.max(1, minMatches)) * 40));
  }

  if (careerOk || cycle.visible || keywordCount > 0) {
    score = Math.max(score, 40);
  }

  if (keywordCount >= minMatches || (careerOk && keywordCount > 0)) {
    score = Math.max(score, 50);
  }

  if (careerOk && keywordCount >= minMatches) {
    score = Math.max(score, 70);
  }

  if (cycle.valid && careerOk && keywordCount >= minMatches) {
    score = Math.max(score, 90);
  }

  if (status === 'NO APTO') {
    score = Math.min(score, 70);
  }

  if (status === 'OBSERVADO') {
    score = Math.min(Math.max(score, 50), 85);
  }

  return Math.max(0, Math.min(100, score));
}

function formatName(name) {
  const clean = name.replace(/\s+/g, ' ').trim();

  if (clean === clean.toUpperCase()) {
    return clean.toLowerCase().replace(/\b\p{L}/gu, (letter) => letter.toUpperCase());
  }

  return clean;
}

function capitalize(value) {
  return value ? value.charAt(0).toUpperCase() + value.slice(1) : value;
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
