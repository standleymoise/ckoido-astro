// Envío de los formularios a WordPress (plugin wordpress/ckoido-blog) sin salir de la página.
// Cada <form data-formulario> necesita un elemento [data-estado] (aria-live) para los mensajes.

type Mensajes = { ok: string; error: string; enviando: string };

const porDefecto: Mensajes = {
  ok: '¡Gracias! Recibimos su mensaje.',
  error: 'No se pudo enviar. Revise su conexión e intente de nuevo.',
  enviando: 'Enviando…',
};

function iniciar(form: HTMLFormElement) {
  const estado = form.parentElement?.querySelector<HTMLElement>('[data-estado]') ?? null;
  const boton = form.querySelector<HTMLButtonElement>('button[type="submit"]');
  const mensajes: Mensajes = {
    ok: form.dataset.ok || porDefecto.ok,
    error: porDefecto.error,
    enviando: porDefecto.enviando,
  };

  const mostrar = (texto: string, tipo: 'ok' | 'error' | 'info') => {
    if (!estado) return;
    estado.textContent = texto;
    estado.dataset.tipo = tipo;
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const textoBoton = boton?.textContent;
    if (boton) {
      boton.disabled = true;
      boton.textContent = mensajes.enviando;
    }
    mostrar('', 'info');

    try {
      const res = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
      });
      if (res.ok) {
        form.reset();
        mostrar(mensajes.ok, 'ok');
      } else {
        const data = await res.json().catch(() => null);
        // 400 y 429 traen una explicación pensada para la persona («Revise el correo electrónico.»).
        mostrar([400, 429].includes(res.status) && data?.message ? data.message : mensajes.error, 'error');
      }
    } catch {
      mostrar(mensajes.error, 'error');
    } finally {
      if (boton) {
        boton.disabled = false;
        boton.textContent = textoBoton ?? '';
      }
    }
  });
}

document.querySelectorAll<HTMLFormElement>('form[data-formulario]').forEach(iniciar);
