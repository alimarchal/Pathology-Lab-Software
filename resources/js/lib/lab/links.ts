import type { WorklistItem } from '@/lib/lab/types';

/** Where a worklist line opens: the order's result sheet for lab tests, the narrative editor for imaging / histopathology lines. */
export const itemHref = (i: Pick<WorklistItem, 'kind' | 'id' | 'order_id'>): string => (i.kind === 'lab' ? `/lab/orders/${i.order_id}/results` : `/lab/narrative/${i.id}`);
