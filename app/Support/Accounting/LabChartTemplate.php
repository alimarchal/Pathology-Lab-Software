<?php

namespace App\Support\Accounting;

/**
 * The chart of accounts of a Pakistani diagnostic lab (PKR). Static part only: cash drawers per branch and revenue per department
 * are added by ChartSeeder from the company's own branches and departments.
 *
 * Row: code => [name, type, section, parent code|null, is_group, role|null, cash_flow|null, is_contra, name_ur|null]
 * Account roles are how posting finds accounts; no posting code ever contains an account code.
 */
final class LabChartTemplate
{
    public const GROUP_CASH = '1110';

    public const GROUP_REVENUE = '4100';

    /** Every role the lab chart defines, plus the two that are mapped per branch / department. @return list<string> */
    public static function roles(): array
    {
        return array_values(array_unique(array_merge(['cash', 'revenue'], array_filter(array_map(fn ($a) => $a[5], self::accounts())))));
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: bool, 5: ?string, 6: ?string, 7: bool, 8: ?string}> */
    public static function accounts(): array
    {
        $a = [];
        $add = function (string $code, string $name, string $type, string $section, ?string $parent, bool $group = false, ?string $role = null, ?string $cashFlow = null, bool $contra = false, ?string $ur = null) use (&$a): void {
            $a[$code] = [$name, $type, $section, $parent, $group, $role, $cashFlow, $contra, $ur];
        };

        // ---- assets
        $add('1000', 'Assets', 'ASSET', 'current_asset', null, true, null, null, false, 'اثاثے');
        $add('1100', 'Current Assets', 'ASSET', 'current_asset', '1000', true);
        $add('1110', 'Cash in Hand', 'ASSET', 'current_asset', '1100', true, null, 'cash', false, 'نقد رقم');
        $add('1120', 'Bank Accounts', 'ASSET', 'current_asset', '1100', true, null, 'cash', false, 'بینک');
        $add('1121', 'Bank - Main Current Account', 'ASSET', 'current_asset', '1120', false, 'bank', 'cash');
        $add('1130', 'Card Payment Clearing (POS)', 'ASSET', 'current_asset', '1100', false, 'card_clearing', 'cash');
        $add('1135', 'Mobile Wallet Clearing (JazzCash / Easypaisa)', 'ASSET', 'current_asset', '1100', false, 'wallet', 'cash');
        $add('1140', 'Trade Receivables', 'ASSET', 'current_asset', '1100', true, null, null, false, 'قابل وصول رقم');
        $add('1141', 'Receivables - Patients', 'ASSET', 'current_asset', '1140', false, 'ar');
        $add('1142', 'Receivables - Corporate & Panel Clients', 'ASSET', 'current_asset', '1140', false, 'ar_corporate');
        $add('1143', 'Receivables - Insurers & TPAs', 'ASSET', 'current_asset', '1140', false, 'ar_insurer');
        $add('1150', 'Advances & Deposits', 'ASSET', 'current_asset', '1100', true);
        $add('1151', 'Advances to Suppliers', 'ASSET', 'current_asset', '1150', false, 'supplier_advances');
        $add('1152', 'Staff Advances', 'ASSET', 'current_asset', '1150', false, 'staff_advances');
        $add('1160', 'Inventory', 'ASSET', 'current_asset', '1100', true, null, null, false, 'ذخیرہ');
        $add('1161', 'Inventory - Reagents & Consumables', 'ASSET', 'current_asset', '1160', false, 'inventory');
        $add('1165', 'Stock in Transit Between Branches', 'ASSET', 'current_asset', '1160', false, 'inventory_transit');
        $add('1170', 'Prepaid Expenses', 'ASSET', 'current_asset', '1100', false, 'prepaid');
        $add('1500', 'Non-current Assets', 'ASSET', 'noncurrent_asset', '1000', true, null, 'investing');
        $add('1510', 'Laboratory Equipment', 'ASSET', 'noncurrent_asset', '1500', false, 'equipment', 'investing');
        $add('1519', 'Accumulated Depreciation - Equipment', 'ASSET', 'noncurrent_asset', '1500', false, 'accumulated_depreciation', 'investing', true);

        // ---- liabilities
        $add('2000', 'Liabilities', 'LIABILITY', 'current_liability', null, true, null, null, false, 'واجبات');
        $add('2100', 'Current Liabilities', 'LIABILITY', 'current_liability', '2000', true);
        $add('2110', 'Accounts Payable - Suppliers', 'LIABILITY', 'current_liability', '2100', false, 'ap', null, false, 'قابل ادائیگی');
        $add('2120', 'Referrer Commission Payable', 'LIABILITY', 'current_liability', '2100', false, 'commission_payable');
        $add('2130', 'Customer Advances & Deposits', 'LIABILITY', 'current_liability', '2100', false, 'customer_advances');
        $add('2140', 'Taxes Payable', 'LIABILITY', 'current_liability', '2100', true);
        $add('2141', 'Sales Tax Payable', 'LIABILITY', 'current_liability', '2140', false, 'tax_payable');
        $add('2142', 'Withholding Tax Payable', 'LIABILITY', 'current_liability', '2140', false, 'withholding_payable');
        $add('2150', 'Accrued Expenses', 'LIABILITY', 'current_liability', '2100', false, 'accrued_expenses');
        $add('2500', 'Non-current Liabilities', 'LIABILITY', 'noncurrent_liability', '2000', true, null, 'financing');
        $add('2510', 'Long-term Loans', 'LIABILITY', 'noncurrent_liability', '2500', false, 'long_term_loans', 'financing');

        // ---- equity
        $add('3000', 'Equity', 'EQUITY', 'equity', null, true, null, null, false, 'سرمایہ');
        $add('3100', "Owner's Capital", 'EQUITY', 'equity', '3000', false, 'capital', 'financing');
        $add('3200', 'Retained Earnings', 'EQUITY', 'equity', '3000', false, 'retained_earnings');
        $add('3300', "Owner's Drawings", 'EQUITY', 'equity', '3000', false, 'drawings', 'financing', true);
        $add('3900', 'Opening Balance Equity', 'EQUITY', 'equity', '3000', false, 'opening_balance_equity');

        // ---- income
        $add('4000', 'Income', 'INCOME', 'revenue', null, true, null, null, false, 'آمدنی');
        $add('4100', 'Diagnostic Service Revenue', 'INCOME', 'revenue', '4000', true);
        $add('4190', 'Revenue - Packages & Health Checks', 'INCOME', 'revenue', '4100', false, 'revenue_package');
        $add('4195', 'Revenue - Home Collection & Other Charges', 'INCOME', 'revenue', '4100', false, 'revenue_other');
        $add('4200', 'Discounts & Waivers Allowed', 'INCOME', 'contra_revenue', '4000', true);
        $add('4201', 'Discount Allowed', 'INCOME', 'contra_revenue', '4200', false, 'discount_allowed', null, true);
        $add('4202', 'Insurance Contractual Adjustments', 'INCOME', 'contra_revenue', '4200', false, 'contractual_adjustment', null, true);
        $add('4300', 'Other Income', 'INCOME', 'other_income', '4000', true);
        $add('4301', 'Miscellaneous Income', 'INCOME', 'other_income', '4300', false, 'other_income');

        // ---- expenses
        $add('5000', 'Expenses', 'EXPENSE', 'operating_expense', null, true, null, null, false, 'اخراجات');
        $add('5100', 'Cost of Services', 'EXPENSE', 'cost_of_services', '5000', true);
        $add('5101', 'Reagents & Chemicals Consumed', 'EXPENSE', 'cost_of_services', '5100', false, 'reagent_expense');
        $add('5103', 'Inventory Wastage & Adjustments', 'EXPENSE', 'cost_of_services', '5100', false, 'inventory_adjustment');
        $add('5104', 'Outsourced Tests (Reference Lab)', 'EXPENSE', 'cost_of_services', '5100', false, 'outsourced_expense');
        $add('5200', 'Referrer Commission Expense', 'EXPENSE', 'operating_expense', '5000', false, 'commission_expense');
        $add('5300', 'Salaries & Wages', 'EXPENSE', 'operating_expense', '5000', false, 'salary_expense');
        $add('5400', 'Rent', 'EXPENSE', 'operating_expense', '5000', false, 'rent_expense');
        $add('5500', 'Utilities (Electricity, Gas, Water, Internet)', 'EXPENSE', 'operating_expense', '5000', false, 'utilities_expense');
        $add('5600', 'Repairs & Instrument Maintenance', 'EXPENSE', 'operating_expense', '5000', false, 'maintenance_expense');
        $add('5610', 'Courier, Transport & Sample Carriage', 'EXPENSE', 'operating_expense', '5000', false, 'courier_expense');
        $add('5700', 'Depreciation (placeholder)', 'EXPENSE', 'operating_expense', '5000', false, 'depreciation_expense');
        $add('5800', 'Bank & Card Charges', 'EXPENSE', 'other_expense', '5000', false, 'bank_charges');
        $add('5810', 'Bad Debts Written Off', 'EXPENSE', 'operating_expense', '5000', false, 'bad_debt');
        $add('5880', 'Cash Over / Short', 'EXPENSE', 'other_expense', '5000', false, 'cash_over_short');
        $add('5900', 'Miscellaneous Expense', 'EXPENSE', 'operating_expense', '5000', false, 'misc_expense');

        return $a;
    }
}
