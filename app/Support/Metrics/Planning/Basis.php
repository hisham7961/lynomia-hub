<?php

namespace App\Support\Metrics\Planning;

use App\Support\Metrics\MetricRegistry;

/** ما يُوازَن ويُتوقَّع: أربعةُ أرقامٍ لها تعريفُها في موضعها، ولا رقمَ خامساً هنا. واسمُ كلٍّ منها يقول من أين هو. */
final class Basis
{
    public const SALES = MetricRegistry::CONFIRMED;
    public const INCOME = 'books.income';
    public const EXPENSE = 'books.expense';
    public const PROFIT = 'books.profit';

    /** الأساسُ ⇒ [اسمُه، تعريفُه، اسمُ موازنته] */
    public const ALL = [
        self::SALES => ['المبيعات المؤكدة', 'مجموعُ بنود أوامر البيع المؤكّدة قبل الضريبة، بيوم الأمر. لا تُطرح منه المرتجعات.', 'موازنة المبيعات المؤكدة'],
        self::INCOME => ['إيراد الدفاتر', 'حساباتُ الإيراد في القيود المرحّلة بتاريخ القيد.', 'موازنة إيراد الدفاتر'],
        self::EXPENSE => ['مصروفات الدفاتر', 'حساباتُ المصروف في القيود المرحّلة بتاريخ القيد، ومنها الإهلاك. لا تدخلها تكلفةُ المبيعات.', 'موازنة مصروفات الدفاتر'],
        self::PROFIT => ['الربح في الدفاتر', 'إيرادُ الدفاتر ناقصَ تكلفة المبيعات والمصروفات.', 'موازنة الربح في الدفاتر'],
    ];

    public static function known(string $basis): bool
    {
        return isset(self::ALL[$basis]);
    }

    public static function label(string $basis): string
    {
        return $basis === MetricRegistry::INVOICED ? MetricRegistry::get($basis)->label : self::ALL[$basis][0];
    }

    public static function isBooks(string $basis): bool
    {
        return str_starts_with($basis, 'books.');
    }

    /** الزيادةُ خيرٌ إلا في المصروف */
    public static function moreIsBetter(string $basis): bool
    {
        return $basis !== self::EXPENSE;
    }
}
