import { Children, isValidElement, type ReactNode } from 'react';

/** Best-effort plain text of a rendered cell (strings, numbers, nested elements' children). Used for print and the server PDF. */
export function nodeText(node: ReactNode): string {
    if (node === null || node === undefined || typeof node === 'boolean') return '';
    if (typeof node === 'string' || typeof node === 'number') return String(node);
    if (Array.isArray(node)) return node.map(nodeText).join(' ').replace(/\s+/g, ' ').trim();
    if (isValidElement<{ children?: ReactNode; 'aria-hidden'?: unknown }>(node)) {
        if (node.props['aria-hidden']) return '';
        return Children.toArray(node.props.children).map(nodeText).join(' ').replace(/\s+/g, ' ').trim();
    }
    return '';
}
