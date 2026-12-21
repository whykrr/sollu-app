<div class="inv-pdf-footer">
    <table class="inv-pdf-footer-table">
        <tr>
            <td style="text-align: left;">
                {{ $footerLabel ?? ($business?->name ?? config('app.name', 'Sollu App')) }} &bull; Dicetak: {{ now()->format('d/m/Y H:i') }}
            </td>
            <td style="text-align: right;">
                <span class="inv-pdf-footer-page"></span>
            </td>
        </tr>
    </table>
</div>
