/** Shapes of the /admin/api payloads (docs/api/admin-contracts.md). */
export interface TestRow {
    id: string;
    code: string;
    name: string;
    kind: 'lab' | 'imaging' | 'narrative';
    department_id: string;
    category_id: string | null;
    department: string | null;
    category: string | null;
    sample_type_id: string | null;
    sample_type: string | null;
    container_id: string | null;
    container: string | null;
    tat_hours: number;
    base_price: string;
    is_outsourced: boolean;
    is_active: boolean;
    parameters_count: number | null;
    review_count: number | null;
    /** numeric parameters of this test that have no numeric reference range */
    range_needed_count?: number | null;
}

export interface RangeRow {
    id?: string;
    sex: 'any' | 'male' | 'female';
    age_min_days: number;
    age_max_days: number | null;
    low: string | null;
    high: string | null;
    critical_low: string | null;
    critical_high: string | null;
    text_range: string | null;
    method_id?: string | null;
    effective_from?: string | null;
    effective_to?: string | null;
    needs_review?: boolean;
    reviewed_at?: string | null;
    source_type?: string | null;
    citation?: string | null;
    source_badge?: string | null;
}

export interface ParameterRow {
    id: string;
    kind: 'parameter' | 'heading';
    parent_id: string | null;
    code: string;
    name: string;
    unit_id: string | null;
    unit: string | null;
    result_type: 'numeric' | 'text' | 'option' | 'formula' | null;
    decimals: number | null;
    formula: string | null;
    sort_order: number;
    is_reportable: boolean;
    is_active: boolean;
    allow_default: boolean;
    default_value: string | null;
    options: Array<{ label: string; is_abnormal: boolean }>;
    ranges: RangeRow[];
}

export interface TestDetail extends TestRow {
    short_name: string | null;
    applicable_sex: 'any' | 'male' | 'female';
    sample_volume_ml: string | null;
    fasting_required: boolean;
    preparation: string | null;
    repeat_warning_days?: number | null;
    method_id: string | null;
    narrative_template_id: string | null;
    aliases: string[];
    prices: Array<{ price_list_id: string; price: string }>;
    consumables: Array<{ item_id: string; quantity_per_test: string }>;
    parameters: ParameterRow[];
}
