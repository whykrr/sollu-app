<style>
    @page {
        margin: 8mm 9mm 11mm 9mm;
    }

    body {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 9px;
        line-height: 1.28;
        color: #1e293b;
        margin: 0;
        padding: 0;
    }

    .inv-doc-header {
        border-bottom: 1.5px solid #0f172a;
        padding-bottom: 5px;
        margin-bottom: 8px;
    }

    .inv-doc-title {
        font-size: 13.5px;
        font-weight: bold;
        margin: 0;
        color: #0f172a;
        text-transform: uppercase;
    }

    .inv-doc-subtitle {
        font-size: 8.5px;
        color: #475569;
        margin: 2px 0 0 0;
    }

    .inv-section-title,
    .section-title {
        font-size: 9.5px;
        font-weight: bold;
        color: #0f172a;
        margin: 8px 0 3px 0;
        padding-bottom: 2px;
        border-bottom: 1px solid #cbd5e1;
    }

    .info-table,
    .header-info,
    .meta {
        width: 100%;
        border-collapse: collapse;
        margin: 0 0 7px 0;
        font-size: 8.5px;
    }

    .info-table td,
    .header-info td,
    .meta td {
        vertical-align: top;
        padding: 1.5px 4px;
    }

    .info-table.bordered td,
    .inv-meta-box td {
        border: 0.75px solid #cbd5e1;
        padding: 2.5px 5px;
    }

    .items-table,
    .table-data,
    table.items,
    .inv-table {
        width: 100%;
        border-collapse: collapse;
        margin: 0 0 7px 0;
        font-size: 8.2px;
    }

    .items-table thead,
    .table-data thead,
    table.items thead,
    .inv-table thead {
        display: table-header-group;
    }

    .items-table tfoot,
    .table-data tfoot,
    table.items tfoot,
    .inv-table tfoot {
        display: table-row-group;
    }

    .items-table tr,
    .table-data tr,
    table.items tr,
    .inv-table tr {
        page-break-inside: avoid;
    }

    .items-table th,
    .items-table td,
    .table-data th,
    .table-data td,
    table.items th,
    table.items td,
    .inv-table th,
    .inv-table td {
        border: 0.75px solid #cbd5e1;
        padding: 2.5px 4px;
        vertical-align: top;
        text-align: left;
    }

    .items-table th,
    .table-data th,
    table.items th,
    .inv-table th {
        background-color: #f1f5f9;
        font-weight: bold;
        font-size: 8px;
        color: #0f172a;
    }

    .items-table tfoot td,
    .items-table tfoot th,
    .table-data tfoot td,
    .table-data tfoot th,
    table.items tfoot td,
    table.items tfoot th,
    .inv-table tfoot td,
    .inv-table tfoot th {
        background-color: #f8fafc;
        font-weight: bold;
        border-top: 1.5px solid #94a3b8;
    }

    .text-right {
        text-align: right !important;
    }

    .text-center {
        text-align: center !important;
    }

    .signature-table,
    .signatures {
        width: 100%;
        border-collapse: collapse;
        margin-top: 10px;
        text-align: center;
        font-size: 8.2px;
        page-break-inside: avoid;
    }

    .signature-table td,
    .signatures td {
        vertical-align: top;
        padding: 3px 4px;
    }

    .signature-line {
        display: inline-block;
        width: 82%;
        max-width: 165px;
        border-bottom: 1px solid #334155;
        margin: 28px auto 3px auto;
    }

    .sig-space {
        height: 28px;
    }

    .notes-box {
        margin-top: 6px;
        padding: 4px 6px;
        border: 0.75px solid #cbd5e1;
        background-color: #f8fafc;
        font-size: 8.2px;
        page-break-inside: avoid;
    }

    .status-badge {
        display: inline-block;
        padding: 1px 5px;
        border-radius: 2px;
        font-weight: bold;
        font-size: 7.5px;
        color: #fff;
    }

    .void-banner {
        background-color: #fee2e2;
        border: 0.75px solid #ef4444;
        color: #991b1b;
        padding: 4px 7px;
        margin-bottom: 7px;
        font-size: 8px;
        page-break-inside: avoid;
    }

    .inv-pdf-footer {
        position: fixed;
        bottom: -7mm;
        left: 0;
        right: 0;
        font-size: 7.2px;
        color: #64748b;
        border-top: 0.5px solid #cbd5e1;
        padding-top: 2px;
    }

    .inv-pdf-footer-table {
        width: 100%;
        border-collapse: collapse;
    }

    .inv-pdf-footer-page::after {
        content: 'Halaman ' counter(page);
    }

    .watermark {
        position: fixed;
        top: 38%;
        left: 14%;
        font-size: 54px;
        color: rgba(220, 53, 69, 0.14);
        transform: rotate(-35deg);
        z-index: -1;
        white-space: nowrap;
    }
</style>
