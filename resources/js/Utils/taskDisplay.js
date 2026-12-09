/**
 * Helpers consistentes para mostrar el nombre del producto base y el resumen
 * de atributos seleccionados (variant_summary) en Kanban, Pedidos, Historial y Barcodes.
 * Mantiene compatibilidad total con tareas históricas (product_variant_id).
 */

/**
 * Obtiene el resumen legible de atributos (ej. "Talla: M · Color: Blanco") o null si no aplica.
 *
 * @param {any} task
 * @returns {string | null}
 */
export function getTaskVariantSummary(task) {
    if (!task) return null;

    if (task.variant_summary && String(task.variant_summary).trim() !== '') {
        return String(task.variant_summary).trim();
    }

    const selected = Array.isArray(task.selected_attributes) ? task.selected_attributes : [];
    if (selected.length > 0) {
        const parts = selected
            .filter((a) => a && (a.attribute_name || a.option_value))
            .map((a) => (a.attribute_name ? `${a.attribute_name}: ${a.option_value}` : String(a.option_value)));
        if (parts.length > 0) {
            return parts.join(' · ');
        }
    }

    const variant = task.product_variant || task.productVariant || null;
    const label = variant?.name_label ? String(variant.name_label).trim() : '';
    if (label && label.toLowerCase() !== 'estándar' && label.toLowerCase() !== 'estandar') {
        return label;
    }

    return null;
}

/**
 * Obtiene el nombre limpio del producto base (sin duplicar la etiqueta de variante).
 *
 * @param {any} task
 * @returns {string}
 */
export function getTaskProductName(task) {
    if (!task) return 'Producto';

    const product = task.product || task.product_variant?.product || task.productVariant?.product || null;
    if (product?.name) {
        return String(product.name).trim();
    }

    const snapshot = task.item_name_snapshot ? String(task.item_name_snapshot).trim() : '';
    if (!snapshot) return 'Producto';

    // Si es un snapshot legado "Camiseta - Talla M / Azul" y ya tenemos variant_summary, devolver solo el nombre base
    const variant = task.product_variant || task.productVariant || null;
    if (variant?.name_label) {
        const suffix = ` - ${variant.name_label}`;
        if (snapshot.endsWith(suffix)) {
            return snapshot.slice(0, -suffix.length).trim() || snapshot;
        }
    }

    return snapshot;
}

/**
 * Obtiene la etiqueta completa para códigos de barras o texto plano.
 *
 * @param {any} task
 * @returns {string}
 */
export function getTaskFullLabel(task) {
    const name = getTaskProductName(task);
    const summary = getTaskVariantSummary(task);
    return summary ? `${name} (${summary})` : name;
}
