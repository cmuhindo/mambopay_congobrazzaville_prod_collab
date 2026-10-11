<?php

namespace App\Support;

use App\Models\CustomerOffering;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Models\voucherValidity;

/**
 * Builds email-safe HTML for a campaign. Content stays separate from SMTP.
 */
final class NewsletterCampaignRenderer
{
    /**
     * @param  list<array<string, mixed>>  $deals
     */
    public function html(
        NewsletterCampaign $campaign,
        array $deals,
        ?string $unsubscribeUrl,
        bool $isTest = false
    ): string {
        $heading = NewsletterContentSanitizer::heading($campaign->heading);
        $body = NewsletterContentSanitizer::bodyHtml($campaign->body);
        $ctaUrl = NewsletterContentSanitizer::httpUrl($campaign->cta_url);
        $ctaLabel = trim((string) $campaign->cta_label);
        $navy = '#1D4079';
        $green = '#37A954';
        $muted = '#5A6B80';

        $dealRows = '';
        foreach ($deals as $deal) {
            $title = e((string) ($deal['title'] ?? ''));
            $merchant = e((string) ($deal['merchant_name'] ?? ''));
            $summary = e((string) ($deal['short_description'] ?? ''));
            $validity = e((string) ($deal['validity_name'] ?? ''));
            $image = NewsletterContentSanitizer::httpUrl($deal['image_url'] ?? null);
            $link = NewsletterContentSanitizer::httpUrl($deal['cta_url'] ?? null);
            $img = $image
                ? '<img src="'.e($image).'" alt="" width="560" style="display:block;width:100%;max-width:560px;height:auto;border:0;">'
                : '';
            $open = $link ? '<a href="'.e($link).'" style="color:'.$navy.';text-decoration:none;">' : '';
            $close = $link ? '</a>' : '';
            $dealRows .= '<tr><td style="padding:16px 0;border-top:1px solid #E8EEF6;">'
                .$img
                .'<p style="margin:12px 0 4px 0;font-size:18px;font-weight:700;color:'.$navy.';">'.$open.$title.$close.'</p>'
                .($merchant !== '' ? '<p style="margin:0 0 8px 0;font-size:14px;color:'.$muted.';">'.$merchant.'</p>' : '')
                .($summary !== '' ? '<p style="margin:0 0 8px 0;font-size:14px;color:#243044;">'.$summary.'</p>' : '')
                .($validity !== '' ? '<p style="margin:0;font-size:13px;color:'.$muted.';">'.$validity.'</p>' : '')
                .'</td></tr>';
        }

        $cta = '';
        if ($ctaUrl !== null && $ctaLabel !== '') {
            $cta = '<tr><td style="padding:8px 0 24px 0;">'
                .'<a href="'.e($ctaUrl).'" style="display:inline-block;background:'.$green.';color:#ffffff;text-decoration:none;font-weight:700;padding:12px 20px;border-radius:24px;">'
                .e($ctaLabel)
                .'</a></td></tr>';
        }

        $footer = $isTest
            ? '<p style="margin:0;font-size:12px;color:'.$muted.';">This is a MamboPay test email. Live recipients will see an unsubscribe link.</p>'
            : '<p style="margin:0;font-size:12px;color:'.$muted.';">You are receiving this because you subscribed to MamboPay news.</p>'
                .($unsubscribeUrl
                    ? '<p style="margin:12px 0 0 0;font-size:12px;"><a href="'.e($unsubscribeUrl).'" style="color:'.$muted.';">Unsubscribe from MamboPay newsletters</a></p>'
                    : '');

        $headingHtml = $heading !== ''
            ? '<h1 style="margin:0 0 16px 0;font-size:24px;line-height:1.3;color:'.$navy.';">'.e($heading).'</h1>'
            : '';

        $pattern = e($this->patternUrl());

        return '<!DOCTYPE html><html lang="'.e($campaign->language).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
            .'<body style="margin:0;padding:0;background:#F4F7FB;">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#F4F7FB;"><tr><td align="center" style="padding:24px 12px;">'
            .'<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;">'
            .'<tr><td style="background:'.$navy.';padding:0;line-height:0;font-size:0;">'
            .'<img src="'.$pattern.'" alt="MamboPay" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0;">'
            .'</td></tr>'
            .'<tr><td style="padding:28px 24px 8px 24px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#243044;">'
            .$headingHtml.$body
            .'</td></tr>'
            .'<tr><td style="padding:0 24px;font-family:Arial,Helvetica,sans-serif;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0">'.$cta.$dealRows.'</table></td></tr>'
            .'<tr><td style="padding:24px;font-family:Arial,Helvetica,sans-serif;background:#F8FAFC;border-top:1px solid #E8EEF6;">'.$footer.'</td></tr>'
            .'</table></td></tr></table></body></html>';
    }

    public function patternUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/branding/newsletter-pattern.png';
    }

    public function unsubscribeUrl(NewsletterSubscriber $subscriber): string
    {
        $token = $subscriber->ensureUnsubscribeToken();
        $base = rtrim((string) config('app.url'), '/');

        return $base.'/newsletter/unsubscribe/'.$token;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function dealsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $offerings = CustomerOffering::query()
            ->with(['merchant', 'validity'])
            ->whereIn('id', $ids)
            ->whereIn('kind', [CustomerOfferingKinds::GOOD_DEAL, CustomerOfferingKinds::PROMOTION])
            ->get()
            ->keyBy('id');

        $frontend = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $rows = [];
        foreach ($ids as $id) {
            $offering = $offerings->get($id);
            if (! $offering instanceof CustomerOffering) {
                continue;
            }
            $validity = $offering->validity;
            $rows[] = [
                'id' => $offering->id,
                'title' => $offering->title,
                'short_description' => $offering->short_description,
                'merchant_name' => $offering->merchant?->merchant_name,
                'image_url' => $offering->imageUrl(),
                'validity_name' => $validity instanceof voucherValidity ? $validity->validity_name : null,
                'cta_url' => $frontend.'/#/good-deals/'.$offering->id,
            ];
        }

        return $rows;
    }
}
