'use client';

import { useMemo, useState } from 'react';
import { criteria } from '../lib/criteria';

export default function Home() {
  const [position, setPosition] = useState('all');
  const [minMatches, setMinMatches] = useState(criteria.general.minKeywordMatches);
  const [customKeywords, setCustomKeywords] = useState('');
  const [liveKeywords, setLiveKeywords] = useState('');
  const [results, setResults] = useState([]);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [selectedFileCount, setSelectedFileCount] = useState(0);

  const groupedPositions = useMemo(() => {
    return criteria.positions.reduce((groups, item, index) => {
      if (!groups[item.area]) {
        groups[item.area] = [];
      }

      groups[item.area].push({ ...item, index });
      return groups;
    }, {});
  }, []);

  async function handleSubmit(event) {
    event.preventDefault();
    setLoading(true);
    setError('');
    setResults([]);
    setLiveKeywords(customKeywords);

    const form = event.currentTarget;
    const formData = new FormData(form);
    formData.set('position', position);
    formData.set('minMatches', String(minMatches));
    formData.set('customKeywords', customKeywords);

    try {
      const response = await fetch('/api/evaluate', {
        method: 'POST',
        body: formData
      });
      const payload = await response.json();

      if (!response.ok) {
        throw new Error(payload.error || 'No se pudo evaluar el CV.');
      }

      setResults(payload.results || []);
    } catch (submitError) {
      setError(submitError instanceof Error ? submitError.message : 'No se pudo evaluar el CV.');
    } finally {
      setLoading(false);
    }
  }

  return (
    <main className="app-shell">
      <section className="toolbar" aria-labelledby="page-title">
        <div>
          <p className="eyebrow">Filtro avanzado</p>
          <h1 id="page-title">Filtro de CV segun criterios</h1>
        </div>
        <div className="criteria-pill">
          <span>{criteria.positions.length}</span>
          <small>puestos</small>
        </div>
      </section>

      <section className="panel">
        <form className="upload-form" onSubmit={handleSubmit}>
          <div className="field file-field">
            <label htmlFor="cvs">CVs</label>
            <input
              id="cvs"
              name="cvs"
              type="file"
              accept=".docx,.pdf,.txt"
              multiple
              required
              onChange={(event) => setSelectedFileCount(event.target.files?.length || 0)}
            />
            <span>
              DOCX, PDF o TXT · max. {criteria.general.maxUploadMb} MB · puedes seleccionar varios CVs y evaluarlos en un solo envío.
            </span>
            {selectedFileCount > 0 ? <span>{selectedFileCount} archivo(s) seleccionado(s)</span> : null}
          </div>

          <div className="field">
            <label htmlFor="position">Puesto objetivo</label>
            <select id="position" name="position" value={position} onChange={(event) => setPosition(event.target.value)}>
              <option value="all">Todos los puestos</option>
              {Object.entries(groupedPositions).map(([area, areaPositions]) => (
                <optgroup key={area} label={area}>
                  {areaPositions.map((item) => (
                    <option key={item.index} value={item.index}>
                      {item.role}
                    </option>
                  ))}
                </optgroup>
              ))}
            </select>
          </div>

          <div className="field compact">
            <label htmlFor="minMatches">Evidencias minimas</label>
            <input
              id="minMatches"
              name="minMatches"
              type="number"
              min="1"
              max="10"
              value={minMatches}
              onChange={(event) => setMinMatches(event.target.value)}
            />
          </div>

          <div className="field keyword-field">
            <label htmlFor="customKeywords">Palabras clave a verificar</label>
            <textarea
              id="customKeywords"
              name="customKeywords"
              rows="3"
              placeholder="Ej: Python, Canva, reclutamiento, Google Sheets"
              value={customKeywords}
              onChange={(event) => setCustomKeywords(event.target.value)}
            />
            <span>Separa por comas, punto y coma o saltos de linea. En resultados tambien podras seguir escribiendo.</span>
          </div>

          <button className="primary-button" type="submit" disabled={loading}>
            {loading ? 'Evaluando...' : selectedFileCount > 1 ? `Evaluar ${selectedFileCount} CVs` : 'Evaluar CVs'}
          </button>
        </form>
      </section>

      {error ? (
        <section className="notice is-error">
          <p>{error}</p>
        </section>
      ) : null}

      {results.length > 0 ? (
        <section className="results" aria-label="Resultados">
          <div className="section-heading">
            <h2>Resultados</h2>
            <p>{results.length} archivo(s) procesado(s)</p>
          </div>

          <div className="live-search-panel">
            <div>
              <label htmlFor="liveKeywordInput">Buscar palabras al escribir</label>
              <p>Escribe una o varias palabras y cada CV marcara si coincide o no.</p>
            </div>
            <input
              id="liveKeywordInput"
              type="text"
              value={liveKeywords}
              onChange={(event) => setLiveKeywords(event.target.value)}
              placeholder="Ej: Excel, entrevistas, SQL"
            />
          </div>

          {results.map((result) => (
            <ResultCard key={`${result.originalName}-${result.textLength}-${result.error}`} result={result} liveKeywords={liveKeywords} />
          ))}
        </section>
      ) : null}
    </main>
  );
}

function ResultCard({ result, liveKeywords }) {
  const best = result.evaluations?.[0];
  const liveChecks = useMemo(() => {
    const terms = splitKeywords(liveKeywords);
    return terms.map((term) => ({ term, matches: termMatches(result.searchText || '', term) }));
  }, [liveKeywords, result.searchText]);

  return (
    <article className="result-card">
      <div className="result-header">
        <div>
          <h3>{result.originalName}</h3>
          {result.note ? (
            <p>
              {result.note} · {readableChars(result.textLength)}
            </p>
          ) : null}
        </div>

        {best ? (
          <div className="status-stack">
            <span className={`status ${statusClass(best.status)}`}>{best.status}</span>
            <strong>{best.score}%</strong>
          </div>
        ) : null}
      </div>

      {result.error ? (
        <div className="notice is-error inline">
          <p>{result.error}</p>
        </div>
      ) : null}

      {!result.error && best ? (
        <>
          <div className="candidate-profile">
            <div className="candidate-avatar">{initialsFromName(result.profile?.name)}</div>
            <InfoCell label="Nombre extraido" value={result.profile?.name || 'No detectado'} />
            <InfoCell label="Ciclo detectado" value={result.profile?.cycle?.label || 'No visible'} />
            <InfoCell label="Carrera extraida" value={result.profile?.careerLabel || 'No detectada'} />
            <InfoCell label="Experiencia" value={result.profile?.experience?.label || 'No detectada'} badgeClass={result.profile?.experience?.hasExperience ? 'is-ok' : 'is-warn'} />
            <InfoCell label="Condicion academica" value={academicConditionText(result.profile?.degreeBlock)} badgeClass={result.profile?.degreeBlock?.blocked ? 'is-danger' : 'is-ok'} />
          </div>

          <div className="summary-grid">
            <InfoCell label="Area" value={best.area} />
            <InfoCell label="Puesto" value={best.role} />
            <InfoCell label="Ciclo" value={best.cycle.label} />
            <InfoCell label="Carrera para puesto" value={best.careerMatches.length ? best.careerMatches.join(', ') : 'No detectada'} />
          </div>

          <KeywordChecks checks={liveChecks} />

          <div className="experience-block">
            <div className="block-title">
              <span>Experiencia detectada</span>
              <strong>{result.profile?.experience?.hasExperience ? 'Si' : 'No'}</strong>
            </div>
            {result.profile?.experience?.matches?.length ? (
              <div className="chips">
                {result.profile.experience.matches.slice(0, 10).map((item) => (
                  <span key={item}>{item}</span>
                ))}
              </div>
            ) : (
              <p className="muted">No se encontraron practicas, voluntariados, proyectos, trabajos, cursos o certificaciones.</p>
            )}
          </div>

          <div className="evidence-block">
            <div className="block-title">
              <span>Evidencias</span>
              <strong>
                {best.keywordCount}/{best.requiredKeywordCount}
              </strong>
            </div>
            {best.keywordMatches.length ? (
              <div className="chips">
                {best.keywordMatches.slice(0, 12).map((item) => (
                  <span key={item}>{item}</span>
                ))}
              </div>
            ) : (
              <p className="muted">Sin evidencias detectadas.</p>
            )}
          </div>

          <details className="details">
            <summary>Ver diagnostico</summary>
            <div className="diagnosis">
              <DiagnosticList title="Motivos" items={best.reasons} empty="Sin motivos adicionales." />
              <DiagnosticList title="Faltantes" items={best.missing} empty="No hay faltantes principales." />
            </div>
            {result.evaluations.length > 1 ? (
              <div className="alternatives">
                <h4>Mejores coincidencias</h4>
                {result.evaluations.slice(0, 4).map((evaluation) => (
                  <div className="alternative-row" key={`${evaluation.area}-${evaluation.role}`}>
                    <span className={`status ${statusClass(evaluation.status)}`}>{evaluation.status}</span>
                    <span>
                      {evaluation.area} · {evaluation.role}
                    </span>
                    <strong>{evaluation.score}%</strong>
                  </div>
                ))}
              </div>
            ) : null}
          </details>
        </>
      ) : null}
    </article>
  );
}

function InfoCell({ label, value, badgeClass }) {
  return (
    <div>
      <span>{label}</span>
      <strong className={badgeClass ? `mini-state ${badgeClass}` : undefined}>{value}</strong>
    </div>
  );
}

function KeywordChecks({ checks }) {
  if (!checks.length) {
    return <div className="keyword-check-panel live-keyword-results" />;
  }

  const matched = checks.filter((check) => check.matches).length;

  return (
    <div className="keyword-check-panel live-keyword-results">
      <div className="block-title">
        <span>Palabras escritas</span>
        <strong>
          {matched}/{checks.length}
        </strong>
      </div>
      <div className="keyword-check-grid">
        {checks.map((check) => (
          <span className={`keyword-check ${check.matches ? 'is-present' : 'is-missing'}`} key={check.term}>
            <strong>{check.term}</strong>
            <em>{check.matches ? 'Coincide' : 'No coincide'}</em>
          </span>
        ))}
      </div>
    </div>
  );
}

function DiagnosticList({ title, items, empty }) {
  return (
    <div>
      <h4>{title}</h4>
      {items?.length ? (
        <ul>
          {items.map((item) => (
            <li key={item}>{item}</li>
          ))}
        </ul>
      ) : (
        <p className="muted">{empty}</p>
      )}
    </div>
  );
}

function statusClass(status) {
  return {
    APTO: 'is-fit',
    OBSERVADO: 'is-review',
    'NO APTO': 'is-out'
  }[status] || 'is-out';
}

function academicConditionText(degreeBlock) {
  if (degreeBlock?.blocked) {
    return `No admitido: ${(degreeBlock.terms || []).join(', ')}`;
  }

  return 'Admitido: no titulado/bachiller detectado';
}

function initialsFromName(name) {
  if (!name || name === 'No detectado') {
    return 'CV';
  }

  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0])
    .join('')
    .toUpperCase();
}

function readableChars(length) {
  if (!length || length < 1000) {
    return `${length || 0} caracteres`;
  }

  return `${(length / 1000).toFixed(1)}k caracteres`;
}

function splitKeywords(value) {
  const seen = new Set();

  return String(value || '')
    .split(/[\n,;]+/)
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

function termMatches(text, term) {
  const normalizedTerm = normalize(term);

  if (!normalizedTerm) {
    return false;
  }

  if (normalizedTerm.includes(' ')) {
    return text.includes(normalizedTerm);
  }

  return new RegExp(`(^|[^a-z0-9])${escapeRegExp(normalizedTerm)}([^a-z0-9]|$)`, 'i').test(text);
}

function normalize(value) {
  return String(value || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^\p{L}\p{N}+#.]+/gu, ' ')
    .trim();
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
