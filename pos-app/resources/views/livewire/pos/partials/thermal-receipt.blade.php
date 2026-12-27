    {{-- ═══════════════════════════════════════════════════════════════════
         THERMAL RECEIPT AREA (hidden on-screen, visible on print @ 58mm)
         ═══════════════════════════════════════════════════════════════════ --}}
    <div id="thermal-receipt" class="hidden print:block" aria-hidden="true">
        <template x-if="lastOrder">
            <div>
                {{-- SLIP 1: CUSTOMER RECEIPT --}}
                <article class="w-[58mm] bg-white text-black px-2 py-3 flex flex-col gap-2 font-mono tabular-nums">
                    <header class="text-center flex flex-col items-center gap-0.5 pb-2 border-b border-dashed border-black">
                        <h1 class="text-base font-bold tracking-wider uppercase">KOPITIME POS</h1>
                        <p class="text-[10px]">Specialty Coffee &amp; Roastery</p>
                    </header>

                    <section class="flex flex-col items-center gap-0.5 pb-2 border-b border-dashed border-black text-[10px] text-center">
                        <span class="font-bold" x-text="lastOrder ? lastOrder.date_time : ''"></span>
                        <span x-text="lastOrder ? ((lastOrder.order_channel_label ?? lastOrder.order_channel) + (lastOrder.customer_name ? ' · ' + lastOrder.customer_name : '')) : ''"></span>
                    </section>

                    <section class="text-center flex flex-col items-center gap-1 pb-2 border-b border-dashed border-black">
                        <span class="text-[10px] uppercase tracking-widest">NOMOR ANTREAN</span>
                        <span class="text-2xl font-bold leading-none tracking-tight py-0.5" x-text="lastOrder ? lastOrder.queue_number : ''"></span>
                        <span x-show="lastOrder && lastOrder.pager_number"
                              class="px-2 py-0.5 border border-black text-[10px] font-bold tracking-wider uppercase"
                              x-text="'PAGER / MEJA: ' + (lastOrder ? lastOrder.pager_number : '-')"></span>
                        <p class="text-[10px]" x-text="'Estimasi Siap: ± ' + (lastOrder ? formatMinutes(lastOrder.predicted_prep_min) : '12') + ' Menit'"></p>
                    </section>

                    <section class="flex flex-col gap-2 pb-2 border-b border-dashed border-black text-[10px]">
                        <template x-for="item in (lastOrder ? lastOrder.items : [])" :key="item.id">
                            <div class="flex flex-col gap-0.5">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="font-bold" x-text="item.qty + 'x ' + item.name"></span>
                                    <span class="font-bold shrink-0" x-text="'— ' + formatRupiah(item.price * item.qty)"></span>
                                </div>
                                <span x-show="item.note" class="pl-2" x-text="'* ' + item.note"></span>
                            </div>
                        </template>
                    </section>

                    <section class="flex flex-col gap-1 pb-2 border-b border-dashed border-black text-[10px]">
                        <div class="flex items-center justify-between gap-2 font-bold">
                            <span x-text="'TOTAL (' + (lastOrder ? lastOrder.total_cups : 0) + ' Cup):'"></span>
                            <span x-text="formatRupiah(lastOrder ? lastOrder.total_amount : 0)"></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span x-text="lastOrder ? ((lastOrder.payment_method_label ?? lastOrder.payment_method) + ':') : ''"></span>
                            <span class="font-bold" x-text="formatRupiah(lastOrder ? lastOrder.paid : 0)"></span>
                        </div>
                        <div x-show="lastOrder && lastOrder.payment_method === cashMethodValue" class="flex items-center justify-between gap-2 font-bold">
                            <span>Kembalian:</span>
                            <span x-text="formatRupiah(lastOrder ? lastOrder.change : 0)"></span>
                        </div>
                    </section>

                    <footer class="text-center pt-1">
                        <p class="text-[10px] font-bold">Terima Kasih!</p>
                    </footer>
                </article>

                {{-- SLIP 2: BARISTA TICKET --}}
                <template x-if="shiftSetting.queue_mode === 'pager' || (lastOrder && lastOrder.auto_print)">
                    <article class="w-[58mm] bg-white text-black px-2 py-3 flex flex-col gap-3 font-mono tabular-nums page-break-before"
                             style="page-break-before: always; break-before: page;">
                        <div class="border-t border-dashed border-black pt-1 text-center text-[10px]">- - - - - - - - - - - - - - - - - - - -</div>
                        <div class="bg-black text-white py-1 px-2 text-center">
                            <span class="text-[10px] font-bold tracking-wider uppercase">*** TIKET BARISTA ***</span>
                        </div>

                        <header class="text-center flex flex-col items-center gap-1 pb-2 border-b border-dashed border-black">
                            <h2 class="text-base font-bold tracking-tight"
                                x-text="lastOrder ? (lastOrder.queue_number + (lastOrder.pager_number ? ' · PAGER ' + lastOrder.pager_number : '')) : ''"></h2>
                            <p class="text-[10px] font-bold tracking-wider uppercase"
                               x-text="lastOrder ? (String(lastOrder.order_channel_label ?? lastOrder.order_channel).toUpperCase() + ' · ' + lastOrder.time_only + ' WIB') : ''"></p>
                        </header>

                        <section class="flex flex-col gap-2 py-1">
                            <template x-for="item in (lastOrder ? lastOrder.items : [])" :key="item.id">
                                <div class="flex flex-col gap-0.5">
                                    <p class="text-sm font-bold leading-snug" x-text="'[ ] ' + item.qty + 'x ' + item.name"></p>
                                    <p x-show="item.note" class="text-[10px] font-bold pl-3" x-text="'>> CATATAN: ' + item.note"></p>
                                </div>
                            </template>
                        </section>

                        <footer class="pt-2 border-t border-dashed border-black text-center">
                            <p class="text-[10px] font-bold"
                               x-text="'Total: ' + (lastOrder ? lastOrder.total_cups : 0) + ' Cup · Target: ' + (lastOrder ? lastOrder.target_time : '-') + ' WIB'"></p>
                        </footer>
                    </article>
                </template>
            </div>
        </template>
    </div>

    {{-- Print styles --}}
    <style>
        @media print {
            @page { margin: 0; size: 58mm auto; }
            body { background: #FFFFFF !important; }
            body * { visibility: hidden; }
            #thermal-receipt, #thermal-receipt * { visibility: visible; }
            #thermal-receipt {
                display: block !important;
                position: absolute;
                left: 0;
                top: 0;
                width: 58mm;
            }
            .no-print { display: none !important; }
        }
    </style>
