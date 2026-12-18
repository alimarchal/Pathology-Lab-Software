<?php

namespace App\Support\Reports;

/** English + Urdu text of the public report-verification pages: both are shown together because a visitor who scanned a QR code has no language setting. */
final class VerifyText
{
    /** @var array<string, array{0: string, 1: string}> */
    private const T = [
        'title' => ['Report verification', 'رپورٹ کی تصدیق'],
        'valid' => ['Valid report', 'درست رپورٹ'],
        'amended' => ['Amended - newer version issued', 'درست شدہ - نیا ورژن جاری ہو چکا ہے'],
        'revoked' => ['Revoked', 'منسوخ'],
        'expired' => ['Link expired', 'لنک کی مدت ختم'],
        'report_no' => ['Report number', 'رپورٹ نمبر'],
        'version' => ['version', 'ورژن'],
        'date' => ['Report date', 'رپورٹ کی تاریخ'],
        'status' => ['Status', 'حالت'],
        'amended_note' => ['This version has been replaced by a corrected report. Please ask the laboratory for the current version.', 'اس ورژن کی جگہ درست شدہ رپورٹ جاری ہو چکی ہے۔ موجودہ ورژن کے لیے لیب سے رابطہ کریں۔'],
        'revoked_note' => ['This report was withdrawn by the laboratory and must not be relied upon.', 'یہ رپورٹ لیب نے واپس لے لی ہے، اس پر بھروسا نہ کریں۔'],
        'visit' => ['All reports of this visit', 'اس وزٹ کی تمام رپورٹس'],
        'open_pdf' => ['Open PDF', 'PDF کھولیں'],
        'open_pdf_report' => ['Open PDF report', 'PDF رپورٹ کھولیں'],
        'view' => ['View your report', 'اپنی رپورٹ دیکھیں'],
        'confirm' => ['To open the full report, confirm who you are.', 'مکمل رپورٹ کھولنے کے لیے اپنی شناخت کی تصدیق کریں۔'],
        'too_many' => ['Too many wrong attempts. Please try again in 15 minutes or ask the laboratory.', 'بہت زیادہ غلط کوششیں ہو گئیں۔ 15 منٹ بعد دوبارہ کوشش کریں یا لیب سے پوچھیں۔'],
        'too_long' => ['This page was open for too long. Please enter the details again.', 'یہ صفحہ بہت دیر کھلا رہا۔ براہِ کرم تفصیل دوبارہ لکھیں۔'],
        'mismatch' => ['The details did not match. Please check and try again.', 'تفصیل نہیں ملی۔ دیکھ کر دوبارہ کوشش کریں۔'],
        'dob' => ['Patient date of birth (DD-MM-YYYY)', 'مریض کی تاریخِ پیدائش (DD-MM-YYYY)'],
        'pin' => ['PIN given by the laboratory', 'لیب کا دیا ہوا پن'],
        'open' => ['Open report', 'رپورٹ کھولیں'],
        'foot' => ['Report verification service. We never show test results on this page without your confirmation.', 'رپورٹ کی تصدیق کی سروس۔ آپ کی تصدیق کے بغیر ہم اس صفحے پر ٹیسٹ کے نتائج نہیں دکھاتے۔'],
        'not_valid' => ['Not valid', 'درست نہیں'],
        'contact' => ['If you scanned a code on a printed report, please contact the laboratory that issued it.', 'اگر آپ نے چھپی رپورٹ پر کوڈ اسکین کیا تھا تو جاری کرنے والی لیب سے رابطہ کریں۔'],
        'link_invalid' => ['This link is not valid.', 'یہ لنک درست نہیں۔'],
        'not_released' => ['This report has not been released yet. Please contact the laboratory.', 'یہ رپورٹ ابھی جاری نہیں ہوئی۔ براہِ کرم لیب سے رابطہ کریں۔'],
    ];

    /** Both languages as HTML (already escaped), the Urdu one right-to-left on its own line. */
    public static function both(string $key): string
    {
        [$en, $ur] = self::T[$key] ?? [$key, $key];

        return '<span class="en">'.e($en).'</span><span class="ur" lang="ur" dir="rtl">'.e($ur).'</span>';
    }

    /** Translate a controller message that is one of the known English sentences; unknown text is escaped as is. */
    public static function message(string $english): string
    {
        foreach (self::T as $key => [$en]) {
            if ($en === $english) {
                return self::both($key);
            }
        }

        return e($english);
    }
}
