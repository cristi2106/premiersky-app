{{-- One-line footer for the quotation PDF (contracts keep pdf.partials.footer,
     which carries the full legal details). position: fixed, so dompdf repeats
     it on every page. The right-hand cell is left empty on purpose: dompdf
     can't resolve the page total in CSS (counter(pages) prints 0), so
     QuoteRequestController stamps "Page X / Y" there after layout.
     Expects the including document to define the .footer-compact CSS. --}}
<div class="footer-compact">
    <table>
        <tr>
            <td class="footer-contacts">office@premiersky.ro &middot; +40721 974 756 &middot; +40765 020 533 &middot; www.premiersky.ro</td>
            <td class="footer-page"></td>
        </tr>
    </table>
</div>
<div class="footer-bar"></div>
