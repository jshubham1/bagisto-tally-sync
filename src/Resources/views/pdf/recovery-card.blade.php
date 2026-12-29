<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 12px; color: #111827; padding: 24px; }
        .card { border: 2px solid #b91c1c; border-radius: 8px; padding: 20px; }
        .title { color: #b91c1c; font-size: 18px; font-weight: bold; margin: 0 0 8px 0; }
        .key-box { background: #fef2f2; border: 1px dashed #b91c1c; padding: 14px; font-size: 16px; font-weight: bold; letter-spacing: 1px; text-align: center; margin: 14px 0; }
        .steps { margin-top: 14px; padding-left: 18px; }
        .steps li { margin-bottom: 6px; }
    </style>
</head>
<body>
    <div class="card">
        <div class="title">EMERGENCY TALLY BACKUP RECOVERY CARD</div>
        <div><strong>Company:</strong> {{ $company->name }} ({{ $company->company_number }})</div>
        <div><strong>Key Fingerprint:</strong> {{ $keyFingerprint }} | <strong>Generated:</strong> {{ $generatedAt }}</div>

        <div class="key-box">{{ $recoveryKey }}</div>

        @if($qrDataUri)
            <div style="text-align: center; margin: 10px 0;">
                <img src="{{ $qrDataUri }}" alt="Recovery Key QR" style="width: 130px; height: 130px;">
            </div>
        @endif

        <p><strong>Zero-Knowledge Notice:</strong> Your cloud backups are encrypted client-side with AES-256-GCM. Store this printed card in a physical safe.</p>

        <ol class="steps">
            <li>Download the verified <code>.otbak</code> archive from the Cloud Backups portal.</li>
            <li>Run <code>opentally-bridge restore</code> or open the local Restore wizard at <code>http://127.0.0.1:19450/restore</code>.</li>
            <li>Enter the Recovery Key above to decrypt, verify SHA-256 checksums, and extract safely into a side-by-side folder (<code>900001\</code>).</li>
        </ol>
    </div>
</body>
</html>
