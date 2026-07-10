# Filtro avanzado de CV

Aplicacion web en Next.js para subir CVs y evaluarlos segun criterios por area y puesto.

## Ejecutar en local

Instala dependencias:

```bash
npm install
```

Inicia el servidor de desarrollo:

```bash
npm run dev
```

Luego abre:

```text
http://localhost:3000
```

## Subir a Vercel

1. Sube el proyecto a GitHub.
2. Entra a Vercel y elige `Add New Project`.
3. Importa el repositorio.
4. Vercel detectara Next.js automaticamente.
5. Usa estos comandos:

```text
Build Command: npm run build
Output Directory: .next
Install Command: npm install
```

## Formatos aceptados

- `.docx`
- `.pdf`
- `.txt`

## Nota sobre PDFs

En Vercel se leen correctamente los PDFs que tienen texto seleccionable. Si el PDF es escaneado como imagen, se necesita OCR externo o subir una version DOCX/TXT.
