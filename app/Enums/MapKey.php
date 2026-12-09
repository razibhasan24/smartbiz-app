<?php

namespace App\Enums;

/** Logical account roles. Each business maps these to real ledger accounts (account_mappings). */
enum MapKey: string
{
    case CashInHand = 'cash_in_hand';
    case Inventory = 'inventory';
    case Receivable = 'accounts_receivable';
    case Payable = 'accounts_payable';
    case CustomerAdvance = 'customer_advances';
    case SupplierAdvance = 'supplier_advances';
    case SalesRevenue = 'sales_revenue';
    case SalesReturn = 'sales_returns';
    case SalesDiscount = 'sales_discount';
    case PurchaseReturn = 'purchase_returns';
    case Cogs = 'cost_of_goods_sold';
    case OperatingExpense = 'operating_expenses';
    case ServiceIncome = 'service_income';
    case VatPayable = 'vat_payable';
    case VatReceivable = 'vat_receivable';
    case Capital = 'capital';
    case RetainedEarnings = 'retained_earnings';
    case OpeningEquity = 'opening_balance_equity';
    case StockLoss = 'stock_loss';
    case StockGain = 'stock_gain';
    case InterestIncome = 'interest_income';
    case UnearnedInterest = 'unearned_interest_income';
    case InterestExpense = 'interest_expense';
    case DeferredInterest = 'deferred_interest_expense';

    /** @return array<string,array{0:string,1:string}> key => [account name, type] */
    public static function defaults(): array
    {
        return [
            'cash_in_hand' => ['Cash in Hand', 'asset'],
            'inventory' => ['Inventory', 'asset'],
            'accounts_receivable' => ['Accounts Receivable', 'asset'],
            'accounts_payable' => ['Accounts Payable', 'liability'],
            'customer_advances' => ['Customer Advances', 'liability'],
            'supplier_advances' => ['Supplier Advances', 'asset'],
            'sales_revenue' => ['Sales Revenue', 'income'],
            'sales_returns' => ['Sales Returns', 'income'],
            'sales_discount' => ['Sales Discount', 'income'],
            'purchase_returns' => ['Purchase Returns', 'expense'],
            'cost_of_goods_sold' => ['Cost of Goods Sold', 'expense'],
            'operating_expenses' => ['Operating Expenses', 'expense'],
            'service_income' => ['Service Income', 'income'],
            'vat_payable' => ['VAT Payable', 'liability'],
            'vat_receivable' => ['VAT Receivable', 'asset'],
            'capital' => ['Capital', 'equity'],
            'retained_earnings' => ['Retained Earnings', 'equity'],
            'opening_balance_equity' => ['Opening Balance Equity', 'equity'],
            'stock_loss' => ['Stock Loss & Damage', 'expense'],
            'stock_gain' => ['Stock Adjustment Gain', 'income'],
            'interest_income' => ['EMI Interest Income', 'income'],
            'unearned_interest_income' => ['Unearned EMI Interest', 'liability'],
            'interest_expense' => ['EMI Interest Expense', 'expense'],
            'deferred_interest_expense' => ['Deferred EMI Interest', 'asset'],
        ];
    }
}
