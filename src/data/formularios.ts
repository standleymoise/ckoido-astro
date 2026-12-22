// Los formularios de Contacto y Boletín se envían a WordPress (plugin wordpress/ckoido-blog):
// quedan guardados en el panel («Mensajes») y avisan por correo.
import { wpUrl } from './blog';

export const urlFormulario = `${wpUrl}/?rest_route=/ckoido/v1/formulario`;
