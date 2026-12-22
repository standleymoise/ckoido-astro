// Artículos del blog, leídos de WordPress (WP_URL) al construir el sitio.
// - Se usa la forma `?rest_route=` de la API: funciona sin «enlaces lindos» en WordPress.
// - Si WordPress no responde, la construcción falla a propósito: queda en línea la versión anterior
//   en vez de publicarse un blog vacío.
import type { ImageMetadata } from 'astro';
import fotoPorDefecto from '../assets/blog/piscina.png';

export const wpUrl = (process.env.WP_URL || 'https://ckoido.giftsmg.com/wp').replace(/\/$/, '');

export interface Post {
  /** Slug del artículo: /blog/<id>/ */
  id: string;
  data: {
    title: string;
    date: Date;
    excerpt: string;
    image: ImageMetadata | string;
    imageAlt: string;
  };
  /** Contenido del artículo, tal como lo entrega WordPress. */
  html: string;
}

interface EntradaApi {
  slug: string;
  date: string;
  title: { rendered: string };
  excerpt: { rendered: string };
  content: { rendered: string };
  _embedded?: { 'wp:featuredmedia'?: { source_url?: string; alt_text?: string }[] };
}

/** Texto plano a partir del HTML de WordPress. */
const limpiar = (html: string) =>
  html
    .replace(/<[^>]*>/g, ' ')
    .replace(/&nbsp;/g, ' ')
    .replace(/&hellip;/g, '…')
    .replace(/&#0*(\d+);/g, (_, n) => String.fromCodePoint(Number(n)))
    .replace(/&quot;/g, '"')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&')
    .replace(/\s+/g, ' ')
    .trim();

async function leer(): Promise<Post[]> {
  const entradas: EntradaApi[] = [];
  for (let pagina = 1; ; pagina++) {
    const q = new URLSearchParams({
      rest_route: '/wp/v2/posts',
      _embed: 'wp:featuredmedia',
      per_page: '100',
      page: String(pagina),
      // Cambia en cada build: así la caché de WordPress nunca devuelve una copia vieja.
      _v: String(Date.now()),
    });
    const res = await fetch(`${wpUrl}/?${q}`, { signal: AbortSignal.timeout(30_000) });
    if (!res.ok) throw new Error(`WordPress respondió ${res.status} al leer los artículos del blog (${wpUrl})`);
    entradas.push(...((await res.json()) as EntradaApi[]));
    if (pagina >= Number(res.headers.get('X-WP-TotalPages') ?? 1)) break;
  }

  return entradas
    .map((e): Post => {
      const foto = e._embedded?.['wp:featuredmedia']?.[0];
      const title = limpiar(e.title.rendered);
      return {
        id: e.slug,
        data: {
          title,
          // Solo el día: la hora de WordPress es la de Costa Rica y no debe correr la fecha.
          date: new Date(`${e.date.slice(0, 10)}T00:00:00Z`),
          excerpt: limpiar(e.excerpt.rendered),
          // Un artículo sin imagen destacada no rompe el sitio: usa una foto genérica del blog.
          image: foto?.source_url ?? fotoPorDefecto,
          imageAlt: foto?.source_url ? foto.alt_text || title : '',
        },
        html: e.content.rendered,
      };
    })
    .sort((a, b) => b.data.date.getTime() - a.data.date.getTime() || a.id.localeCompare(b.id));
}

let cache: Promise<Post[]> | undefined;
/**
 * Todos los artículos publicados, del más reciente al más antiguo (con la misma fecha, por slug,
 * así el orden es estable entre builds). WordPress se lee una sola vez por construcción.
 */
export const getPosts = (): Promise<Post[]> => (import.meta.env.DEV ? leer() : (cache ??= leer()));

const formatter = new Intl.DateTimeFormat('es-CR', {
  day: 'numeric',
  month: 'long',
  year: 'numeric',
  timeZone: 'UTC', // las fechas se guardan en UTC: evita que se corran un día
});

/** «14 de agosto de 2023» */
export const formatDate = (date: Date) => formatter.format(date);
