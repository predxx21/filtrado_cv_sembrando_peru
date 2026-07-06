# Filtro avanzado de CV

Aplicacion en PHP, HTML y CSS para subir CVs y evaluarlos segun criterios por area y puesto.

## Requisitos

- PHP 8 o superior.
- Extension `ZipArchive` habilitada para leer archivos DOCX.
- Opcional: `pdftotext` instalado para extraer mejor el contenido de PDFs.

## Ejecutar

Desde esta carpeta:

```bash
C:\xampp\php\php.exe -S 127.0.0.1:8000 -t .
```

Luego abre:

```text
http://127.0.0.1:8000
```

En Windows tambien puedes abrir:

```text
start-server.bat
```

## Formatos aceptados

- `.docx`
- `.pdf`
- `.txt`

## PDFs

El sistema intenta leer PDFs en este orden:

1. `pdftotext`, si esta instalado.
2. Lectura basica interna del PDF.
3. OCR automatico con Tesseract + Poppler, si estan instalados.
4. Conversion interna a DOCX/TXT con LibreOffice, si esta instalado.

El proyecto incluye `tools/tessdata/spa.traineddata` para que Tesseract pueda aplicar OCR en español. Los PDFs escaneados como imagen requieren Tesseract + Poppler instalados.
