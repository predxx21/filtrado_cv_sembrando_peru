import './globals.css';

export const metadata = {
  title: 'Filtro de CV',
  description: 'Sistema de filtrado avanzado de CVs'
};

export default function RootLayout({ children }) {
  return (
    <html lang="es">
      <body>{children}</body>
    </html>
  );
}
