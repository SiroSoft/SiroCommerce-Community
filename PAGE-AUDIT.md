# PAGE-AUDIT — Storefront, theo route đã truy cập thật trên PROD + build đã fix

- **Branch:** `fix/storefront-ui-user-shots` — commit `c8d6e163` (local only, KHÔNG push, KHÔNG PR)
- **Base:** `fc1f788e` | **Prod:** `https://ecommerce.sirophp.com` (0.3.10.11 — Team 1 redeploy, phát hiện 2 Dec ~03:00 ICT trong vòng này)
- **Ngày chụp before-shot:** 1–2 Dec 2026 (worker vòng này, real Chromium, backend thật)
- **Shots:** `~/workspace/siro-commerce/ui-audit-shots/storefront-ui-user/pages/` — 304 file (before); `after/` — xem bảng §6
- **Cách đọc:** "Đã mở" = đã mở trực tiếp page đó trên prod bằng real Chromium ở width ghi rõ, có full-page screenshot (`-full`) + top screenshot (`-top`). Shot là **before** (prod chưa fix). "Chưa check" = chưa mở — KHÔNG được hiểu là pass. Chi tiết lỗi từng route (đọc shot, đối chiếu code) phần lớn **chưa đọc xong** — bảng dưới ghi đúng phạm vi đã làm; xem thêm UI-USER-SHOTS-REPORT.md cho các lỗi đã xác định root cause.
- **Verify sau fix:** các mục §6 — mở trực tiếp trên build local (build5/build6, `NEXT_PUBLIC_STOREFRONT_PURCHASE_SOURCE=api`) + API prod thật qua CORS bridge (Playwright route interception; xem UI-USER-SHOTS-REPORT.md § "Ghi chú verify").

## 1. Route đã mở (có before-shot)

| Route (URL prod) | Width đã chụp | Shot | Ghi chú |
|---|---|---|---|
| Home `/` | 1440 / 1024 / 390 | `pages/home/` (6) | Đã mở |
| Search `/search` | 1440 / 1024 / 390 | `pages/search/` (6) | Đã mở |
| Search `?q=linen` | 1440 / 1024 / 390 | `pages/search-q-linen/` (6) | Đã mở |
| Search `?q=zzzznothing` (0 kết quả) | 1440 / 1024 / 390 | `pages/search-q-zzzznothing/` (6) | Đã mở |
| Category `/category/apparel` | 1440 / 1024 / 390 | `pages/category-apparel/` (6) | Đã mở; counts sai đã fix theo facet (xem report §9b) |
| Category `/category/home-living` | 1440 / 1024 / 390 | `pages/category-home-living/` (6) | Đã mở |
| Category `/category/food-beverage` | 1440 / 1024 / 390 | `pages/category-food-beverage/` (6) | Đã mở |
| Category `/category/personal-care` | 1440 / 1024 / 390 | `pages/category-personal-care/` (6) | Đã mở; category này từng biến mất khỏi directory do đếm theo slice trang 1 (đã fix) |
| Cart `/cart` | **chỉ 1440** | `pages/cart/` (2) | Đã mở 1440; **1024/390 đã verify sau fix (run 2): không tràn, summary đủ — xem §6** |
| Account `/account` | 1440 / 1024 / 390 | `pages/account/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Login `/login` | 1440 / 1024 / 390 | `pages/login/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Register `/register` | 1440 / 1024 / 390 | `pages/register/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Sign-in `/sign-in` | 1440 / 1024 / 390 | `pages/sign-in/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Wishlist `/wishlist` | 1440 / 1024 / 390 | `pages/wishlist/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Compare `/compare` | 1440 / 1024 / 390 | `pages/compare/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Gift card `/gift-card` | 1440 / 1024 / 390 | `pages/gift-card/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Quote `/quote` | 1440 / 1024 / 390 | `pages/quote/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| 404 `/definitely-not-a-page-12345` | 1440 / 1024 / 390 | `pages/definitely-not-a-page-12345/` (6) | Đã mở (chưa đọc chi tiết lỗi) |
| Header 980px (home / category-apparel / PDP crew-tee / search) | 980 | `pages/header-980/` (8) | Đã mở; lỗi đè nhau đã fix theo F5 (xem report §5) |
| Header 768px (các page tương tự) | 768 | `pages/header-768/` (8) | Đã mở; lỗi đè nhau đã fix theo F5 |
| Header VI 1180/1440 (home / apparel / PDP crew-tee) | 1180 / 1440 | `header-vi-1180-*.png`, `header-vi-1440-*.png` (6) | Đã mở; locale vi là 1 trong 2 locale nhãn dài gây tràn header |
| PDP — 29/30 sản phẩm (xem §2) | 1440 / 1024 / 390 | `pages/product/<slug>/` (174) | Đã mở; fix theo family (localize category, Q&A localize, size-guide slot) |

## 2. PDP — 30/30 slug đã mở (đủ, không còn slug chưa check)

Đã mở (mỗi slug 6 shot: 1440/1024/390 full+top):

- broad-spectrum-spf50-sunscreen, brushed-wool-throw-blanket, calming-rosehip-body-wash, ceremonial-grade-matcha, dried-lotus-seed-tea, fsc-oak-desk-tray, gentle-green-tea-facial-cleanser, gift-wrapping-service, hand-thrown-stoneware-bowl, home-brew-guide-ebook, jasmine-oolong-tea, lined-leather-utility-sling, linen-mandarin-shirt, linen-starter-set, linen-tie-front-blouse, melange-wool-overshirt, morning-ritual-gift-set, **natural-latex-mattress** (đã mở vòng tiếp theo, 2 Dec ~05:xx ICT — before `pages/product/natural-latex-mattress/`, after `after/pdp-mattress-*`; tìm thấy lỗi waitlist CSS + lỗi grid overlap mọi PDP, xem §4), **organic-cotton-crew-tee** (user chỉ đích danh — "lỗi nặng UI"), packable-rope-sun-hat, refillable-bamboo-toothbrush-set, rigid-indigo-denim-trousers, shea-repair-hand-cream, single-origin-arabica-coffee, single-origin-cacao-drinking-chocolate, speckled-stoneware-serving-jug, stainless-steel-flask-500ml, stonewashed-linen-bedding-set, structured-canvas-tote, wildflower-honey-jar.

**Chưa check:** (không còn — đủ 30/30).

## 3. Route CHƯA CHECK (chưa mở — không phải pass)

| Route | Trạng thái |
|---|---|
| Checkout — đủ các bước (delivery details, shipping, payment, confirm) | **ĐÃ CHECK (run 2 + run 4).** Checkout là one-page: form delivery + fulfillment + payment + "Place order" cùng 1 trang; điền thử ok 1440/1024/390, không tràn. **Không bấm Place order** |
| CMS pages (about / shipping / returns / privacy / terms… — toàn bộ) | **ĐÃ CHECK — KHÔNG CÓ CONTENT trên prod (run 1).** 14 slug đều "Page not found" trên prod lẫn local; API `/api/pages/<slug>` trả `Page not found`. **Vòng tiếp theo: ĐÃ TÌM ROOT CAUSE + ĐÃ THÊM SEED** — seeder cũ chỉ seed 5 slug sai scope (`default/default/VND` vs scope thật `default/web/en/USD`); code mới seed 14 slug × 3 scope = 42 dòng + lệnh `demo:seed-pages`, idempotent, test 4/60 OK. **Chưa seed prod** — cần deploy + chạy lệnh trên backend prod (Team 1/user). Xem UI-USER-SHOTS-REPORT.md §11e |
| PDP `/product/natural-latex-mattress` | **ĐÃ CHECK (vòng tiếp theo, 2 Dec ~05:xx ICT).** Before + after 1440/1024/390; lỗi waitlist CSS + lỗi grid overlap mọi PDP đã fix + verify — xem §4, §6 |
| Cart `/cart` ở 1024 / 390 | **Đã verify sau fix (run 2): không tràn, summary đủ — xem §6** |
| Header ở width trung gian ngoài 768/980 (VD 1024, 1180, 1200) cho các locale còn lại (EN/JA/DE/ZH) | **Đã check một phần:** EN 980/1024 + VI 1180/1440 không tràn; JA 1024/390 không tràn (run 3). DE/ZH ở width trung gian chưa check đầy đủ |
| Tương tác click thử (filter, sort, size guide mở, ask a question submit, add to cart…) | **Đã check (run 1–7, xem §6):** filter/sort/per-page đủ (run 1); size guide mở dialog (run 3); Q&A empty-submit bị native validation chặn (run 5); add to cart qua PDP ok (run 2); Quick add → drawer mở + "+" PATCH 200 + persist (run 7) |

## 4. Lỗi đã xác định theo route (từ UI-USER-SHOTS-REPORT.md)

- Home / Search / Category / PDP / mọi page có header: header tràn ở locale nhãn dài (vi/de) — đã fix code (F5), **đã verify không tràn 1440/1180/1024/980/820/700/390 × EN/VI (run 1–2)**.
- PDP (mọi slug): tên category EN trên trang đã dịch; Q&A hardcode EN; size-guide chồng dưới nút Q&A — đã fix code theo family, **đã verify size-guide dialog + Q&A empty state (run 3)**.
- Search `/search` (không query): counts category sai + Personal Care biến mất — đã fix code (facet), **đã verify counts thật 9/8/7/5 (run 3, JA)**.
- Cart `/cart` 1440: line-total $177 vs $59×1; summary cắt mép phải — tiền đã fix code, **đã verify live qty 1→2→3 = $59/$118/$177, subtotal $404, summary đủ, không tràn 1440/1024/390 (run 2)**.
- Mọi page: contact-widget 400 (thiếu `X-Currency`) — đã fix code.
- Modal email-capture (mọi page): nút lệch trái, input viền đỏ oan, copy hardcode EN — đã fix code, **đã verify nút căn giữa + input chỉ đỏ khi lỗi thật (run 3)**; nút × đè mô tả — đã fix CSS, đang verify vòng 5.
- Cart drawer (mọi page): trống trắng do httpOnly cookie — đã fix code (route same-origin), **đã verify đầy đủ (run 7): Quick add mở drawer có line + subtotal, "+" PATCH 200 → ×2 $18, persist trên trang /cart**.
- **PDP (mọi slug, phát hiện từ mattress — vòng tiếp theo): buybox cuộn đè lên ảnh sticky ở desktop** — root cause: slot `pdp.below-gallery` full-width + grid sparse auto-placement đẩy cột mua xuống row 3/col 1 (layout 2 cột sụp thành 1 cột) + gallery sticky vô điều kiện. Đã fix code (`.detail-purchase-column { grid-column: 2; grid-row: 1; }` + reset ở ≤1100px), **đã verify overlap 0 ở 1440/1024/390 trên mattress + crew-tee** (`pdp-gridfix-audit.json`; after `pdp-mattress-gridfix-*`, `pdp-crew-tee-gridfix-*`). Variant `page-gallery-left` đã kiểm bằng phân tích CSS (chỉ đổi tỉ lệ cột, pin + reset áp dụng mọi variant; `focused`/`split-buybox` không có rule riêng) — render live cần đổi theme config (merchant/admin).
- **PDP mattress: form waitlist CSS** — label inline khiến "Notify me about [select]" chung hàng, ô email rớt 1 mình. Đã fix code (label block, control full-width), **đã verify 0 ảnh hỏng / 0 tràn ngang 3 width** (`pdp-mattress-after-audit.json`, `pdp-mattress-after-audit-v2.json`).
- **PDP waitlist: nhãn email sai theo kind** — dùng nhãn back-in-stock cho cả price_drop/preorder. Đã fix code (4 key mới × 5 locale, chọn theo kind), **đã verify bằng browser: price_drop hiện "Target price" + "Email for the price-drop note"** (`pdp-mattress-waitlist-back-1440.png`, `pdp-mattress-waitlist-pricedrop-1440.png`).
- **Gift Wrapping trong drawer bấm "+" vẫn ×1 — KHÔNG phải server cap, là bug frontend** (`CartDrawer.tsx`: line optimistic không có lineId → chỉ sửa state local + refresh cũ ghi đè). Đã fix code (resolve lineId qua `/cart/snapshot` rồi PATCH thật; AbortController; không báo success giả), **đã verify bằng browser thật trên local rig: Quick add → ×1 $5.00 → "+" ngay → ×2 $10.00 "Your bag was updated." → `/cart` giữ ×2 $10.00** (`gift-wrap-audit.json`, `gift-drawer-*.png`, `gift-cart-1440.png`). Không verify được trên prod (0.3.10.11 trả 404 `Variant not found` cho gift variant — cần Team 1 redeploy).
- **Nút "Clear" recently-viewed (footer strip) — ĐÃ VERIFY bằng browser thật:** 2 PDP → strip 2 item + Clear → bấm Clear → 0 card, cả 2 key localStorage `null`, reload vẫn vắng (`recently-viewed-clear-audit.json`, `recently-viewed-strip-before-1440.png`). Lưu ý: prod trả `active:false` cho endpoint settings nên strip không render với API prod — verify dùng mock settings `active:true`.
- Checkout one-page: form delivery render đủ + điền thử ok 1440/1024/390, không tràn (run 2 + run 4); **không bấm Place order** (sẽ tạo đơn thật).
- Footer mọi page: "Ac 2026" typo — đã fix, **đã verify "© 2026 SiroCommerce" (DOM + shot)**.

## 5. Việc còn lại cho page-audit

1. Đọc chi tiết 304 shot đã chụp (account, login, register, sign-in, wishlist, compare, gift-card, quote, 404, từng PDP) và ghi lỗi từng route vào bảng §1 — hiện mới ghi coverage, chưa ghi findings.
2. CMS content seeding lên prod — seed đã có trong code (§11e report), cần deploy + chạy `php siro demo:seed-pages` (Team 1/user).
3. Gift Wrapping check lại trên prod sau khi Team 1 redeploy (prod 0.3.10.11 đang 404 gift variant).
4. Variant `page-gallery-left` của grid PDP — đã kiểm bằng phân tích CSS (xem §4); render live cần đổi theme config (merchant/admin).
5. Full backend suite (ship-gate 0-fail) — XONG, KHÔNG ĐẠT 0-fail. Run 4: 2465 test, 1 error + 7 failures = 6 lỗi base (đã chứng minh trên main thuần, không sửa) + 2 flake (Xdebug, time-boundary — đã chứng minh pass riêng). Merge/release cần quyết định riêng cho 6 lỗi base (xem report §11i).

## 6. Verify sau fix — route đã mở lại trên build đã fix (after-shots)

| Route | Width | Kết quả | Shot |
|---|---|---|---|
| Home `/` EN + VI | 1440 | Giá đúng locale (EN "$58.00…", VI "58,00 US$…"); modal mở đúng sau 8s | `after/prices-home-en-1440.png`, `after/prices-home-vi-1440.png`, `after/modal-1440.png` |
| Search `/search` EN + VI | 1440 | Giá đúng locale; filter/sort/per-page đủ; Quick add hiện | `after/prices-search-en-1440.png`, `after/prices-search-vi-1440.png` |
| Search `/search` JA | 1440/1024/390 | Counts thật 9/8/7/5; section 商品ヘルプ đủ form, gap 0 (1440 đo lại có poll); không tràn | `after/search-ja-1440.png`, `after/search-ja-1024.png`, `after/search-ja-390.png` |
| Cart `/cart` (giỏ thật Sling ×3, Blanket ×2, 2 món ×1) | 1440/1024/390 | Qty + line total đúng ($177 = 3×$59, subtotal $404); summary đủ; không tràn | `after/cart-1440-full.png`, `after/cart-1024-full.png`, `after/cart-390-full.png` |
| PDP `/product/organic-cotton-crew-tee` | 1440/390 | Ảnh thật 0 blank; size-guide dialog đủ bảng S–XL; Q&A empty state "No questions yet"; recently-viewed render 2 item + giá; không tràn 390 | `after/pdp-crew-tee-1440-full.png`, `after/pdp-crew-tee-390.png`, `after/size-guide-dialog-1440.png` |
| Checkout `/checkout` (one-page, điền form thử, không Place order) | 1440/1024/390 | Form delivery + fulfillment + payment render đủ; không tràn | `after/checkout-delivery-1440.png`, `after/checkout-delivery-1024.png`, `after/checkout-delivery-390.png` |
| Header | 980/1024 | 0 overlap; top bar không cắt | `after/header-en-980.png`, `after/header-en-1024.png` |
| Footer (mọi page) | 1440 | "© 2026 SiroCommerce. Made with intention." (DOM + HTML phục vụ; close-up 2x chụp nhầm banner cookie nên không dùng làm bằng chứng) | — |
| PDP `/product/natural-latex-mattress` (vòng tiếp theo) | 1440/1024/390 | Waitlist CSS fix; 0 ảnh hỏng, 0 tràn ngang, giá $129.00/$143.00, Q&A empty state, footer "© 2026"; ảnh chính render thật (naturalWidth 792) | `after/pdp-mattress-1440-full.png`, `after/pdp-mattress-1440-top.png` (+ 1024/390), `after/pdp-mattress-after-audit.json` |
| PDP grid fix — mattress + crew-tee (vòng tiếp theo) | 1440/1024/390 | 1440 = 2 cột thật (gallery 650px + buybox 577px), overlap 0; 1024/390 = 1 cột, gallery static, overlap 0 | `after/pdp-mattress-gridfix-1440-top.png`, `after/pdp-crew-tee-gridfix-1440-top.png` (+ 1024/390), `after/pdp-gridfix-audit.json` |
| PDP waitlist kind switch (vòng tiếp theo) | 1440 | back_in_stock → "Email for the back-in-stock note"; price_drop → "Target price" + "Email for the price-drop note" | `after/pdp-mattress-waitlist-back-1440.png`, `after/pdp-mattress-waitlist-pricedrop-1440.png` |
| Recently-viewed Clear (vòng tiếp theo) | 1440 | Strip 2 item + Clear → bấm Clear → 0 card, localStorage keys `null`, reload vẫn vắng (mock settings `active:true` vì prod trả `active:false`) | `after/recently-viewed-strip-before-1440.png`, `after/recently-viewed-clear-audit.json` |
| Gift Wrapping drawer "+" (vòng tiếp theo, local rig) | 1440 | Quick add → ×1 $5.00 → "+" ngay → ×2 $10.00 "Your bag was updated." → `/cart` giữ ×2 $10.00 | `after/gift-drawer-before-1440.png`, `after/gift-drawer-after-plus-1440.png`, `after/gift-cart-1440.png`, `after/gift-wrap-audit.json` |
| Retake after-shots — chụp lại mới toàn bộ sau test (user order 10:16 ICT) | 1440/1024/390 | 26 PNG + 3 audit JSON, vòng cuối 0 lỗi: home EN full (giá $44–$103), search JA counts 9/8/7/5, search VI giá "66,00 US$…", PDP crew-tee + mattress 1440 2-col (650+577px), waitlist ×2 kind, drawer Sling "+" → ×2 $118 + /cart persist, header 980/1024 0 tràn, checkout, recently-viewed Clear. Chẩn đoán crash Chromium giữa chừng: /tmp đầy 88% (392MB là cache lane khác, không xóa) — fix bằng TMPDIR riêng (xem report §12) | `after/retake-20261202/` — `retake-audit.json`, `retake2-audit.json`, `retake3-audit.json` |
