import type { StorefrontLocale } from "@/lib/locale";

/**
 * Demo catalog copy overlay, keyed by product slug.
 *
 * The seeded catalog exists only in English (products are locale-scoped
 * rows and the demo seed writes locale='en' for both currencies), while
 * the UI locale is independent — so a Vietnamese shopper saw Vietnamese
 * chrome around English product names and descriptions. Category names
 * already solve this with a copy-by-slug overlay (lib/navigation.ts);
 * this is the same pattern for the 30 seeded demo products. Merchant
 * products whose slug is not listed keep their database name/description
 * untouched. English is intentionally absent: it falls back to the
 * database copy, which stays the single source for en.
 *
 * ja/de/zh strings are translated to the same standard as the rest of
 * the locale files and have not had native-speaker review.
 */
export interface ProductCopyEntry {
  name: string;
  description: string;
}

type ProductCopyMap = Record<string, ProductCopyEntry>;

const vi: ProductCopyMap = {
  "linen-mandarin-shirt": { name: "Áo sơ mi linen cổ tàu", description: "Áo linen thoáng mát với cổ tàu gọn gàng, lịch sự cho những ngày nắng ấm." },
  "organic-cotton-crew-tee": { name: "Áo thun cotton hữu cơ cổ tròn", description: "Áo thun cotton hữu cơ độ dày vừa, mềm tay và giữ phom qua nhiều lần giặt." },
  "rigid-indigo-denim-trousers": { name: "Quần denim indigo ống thẳng", description: "Quần denim indigo cứng cáp, ống thẳng, hoàn thiện chỉn chu sẵn sàng cho công việc." },
  "melange-wool-overshirt": { name: "Áo khoác sơ mi len melange", description: "Áo khoác len-cotton chải mềm, phối gọn gàng trên áo thun hoặc áo len mỏng." },
  "linen-tie-front-blouse": { name: "Áo blouse linen thắt nơ cổ", description: "Áo blouse linen nhẹ với cổ thắt nơ mềm mại cho ngày ấm và phong cách dễ phối." },
  "packable-rope-sun-hat": { name: "Mũ nắng dây thừng gấp gọn", description: "Mũ nắng vành rộng bằng dây thừng, gấp phẳng được và giữ phom trong túi." },
  "structured-canvas-tote": { name: "Túi tote canvas đứng phom", description: "Túi tote canvas bền, đứng phom, đủ chỗ cho đồ hằng ngày và dễ mang theo." },
  "lined-leather-utility-sling": { name: "Túi đeo chéo da lót linen", description: "Túi đeo chéo da thuộc thảo mộc, lót linen, càng dùng càng mềm." },
  "natural-latex-mattress": { name: "Nệm cao su thiên nhiên", description: "Nệm cao su thiên nhiên nâng đỡ cân bằng cho giấc ngủ êm ái." },
  "stainless-steel-flask-500ml": { name: "Bình thép không gỉ 500ml", description: "Bình thép không gỉ 500ml gọn nhẹ, sẵn sàng cho đi làm và những chuyến đi ngắn." },
  "hand-thrown-stoneware-bowl": { name: "Bát gốm vuốt tay", description: "Bát gốm vuốt tay men satin, ít lộ vết và xếp chồng dễ dàng." },
  "stonewashed-linen-bedding-set": { name: "Bộ chăn ga linen stonewash", description: "Bộ chăn ga linen pha cotton giặt stonewash, thoáng mát suốt đêm ấm." },
  "fsc-oak-desk-tray": { name: "Khay gỗ sồi FSC để bàn", description: "Khay gỗ sồi FSC giữ chìa khóa, tiền xu và đồ nhỏ hằng ngày ở một nơi." },
  "speckled-stoneware-serving-jug": { name: "Bình rót gốm men đốm", description: "Bình gốm men đốm kích thước vừa cho bàn ăn và rót hằng ngày." },
  "brushed-wool-throw-blanket": { name: "Chăn len chải mềm", description: "Chăn len chải mềm thêm ấm cho ghế mà không làm chật phòng." },
  "gentle-green-tea-facial-cleanser": { name: "Sữa rửa mặt trà xanh dịu nhẹ", description: "Sữa rửa mặt trà xanh dịu nhẹ, làm sạch cặn bẩn hằng ngày mà không gây căng da." },
  "broad-spectrum-spf50-sunscreen": { name: "Kem chống nắng SPF 50 phổ rộng", description: "Kem chống nắng SPF 50 phổ rộng, bảo vệ nhẹ nhàng mỗi ngày trước tia UVA và UVB." },
  "calming-rosehip-body-wash": { name: "Sữa tắm tầm xuân thư giãn", description: "Sữa tắm tầm xuân thư giãn, xả sạch và để lại cảm giác dễ chịu cho da." },
  "shea-repair-hand-cream": { name: "Kem dưỡng tay bơ hạt mỡ", description: "Kem dưỡng tay bơ hạt mỡ thấm nhanh, hợp cho gõ phím và rửa tay thường xuyên." },
  "refillable-bamboo-toothbrush-set": { name: "Bộ bàn chải tre thay đầu", description: "Bộ bàn chải tre thay đầu được, giảm bao bì mà vẫn giữ chất lượng lông chải." },
  "single-origin-arabica-coffee": { name: "Cà phê Arabica đơn nguồn", description: "Cà phê Arabica rang mẻ nhỏ, thể chất mượt và hậu vị sáng, cân bằng." },
  "jasmine-oolong-tea": { name: "Trà ô long hoa nhài", description: "Trà ô long hoa nhài thơm, hậu vị tròn cho nghi thức buổi chiều thư thái." },
  "ceremonial-grade-matcha": { name: "Matcha hạng lễ trà", description: "Matcha hạng lễ trà xay mịn, hợp cả đánh trà truyền thống lẫn pha latte." },
  "dried-lotus-seed-tea": { name: "Trà hạt sen khô", description: "Trà hạt sen không caffeine, vị mềm và ngọt nhẹ ở hậu vị." },
  "single-origin-cacao-drinking-chocolate": { name: "Sô-cô-la uống cacao đơn nguồn", description: "Sô-cô-la uống đơn nguồn đậm hương trái cây, đắng nhẹ và sạch vị." },
  "wildflower-honey-jar": { name: "Mật ong hoa dại", description: "Mật ong hoa dại mẻ nhỏ, hương hoa thơm và hậu vị ngọt chậm." },
  "morning-ritual-gift-set": { name: "Hộp quà nghi thức buổi sáng", description: "Bộ quà buổi sáng sẵn sàng trao tặng: trà ô long hoa nhài, cà phê đơn nguồn và mật ong hoa dại trong một hộp." },
  "home-brew-guide-ebook": { name: "eBook hướng dẫn pha chế tại nhà", description: "Sách hướng dẫn pha chế tại nhà tải xuống, với tỉ lệ từng bước cho cà phê, trà và matcha." },
  "linen-starter-set": { name: "Bộ linen khởi đầu", description: "Bộ khởi đầu gồm những món linen thiết yếu. Chọn từng món riêng lẻ." },
  "gift-wrapping-service": { name: "Dịch vụ gói quà", description: "Dịch vụ gói quà: chúng tôi gói đơn của bạn bằng giấy linen trước khi gửi đi." },
};

const ja: ProductCopyMap = {
  "linen-mandarin-shirt": { name: "リネン マンダリンカラーシャツ", description: "すっきりしたマンダリンカラーの、暖かい日に映える通気性のよいリネンシャツ。" },
  "organic-cotton-crew-tee": { name: "オーガニックコットン クルーTシャツ", description: "洗濯を重ねても形を保つ、柔らかな中厚手のオーガニックコットンTシャツ。" },
  "rigid-indigo-denim-trousers": { name: "リジッドインディゴ デニムパンツ", description: "ストレートレッグで仕事にも使える仕上がりの、しっかりしたインディゴデニム。" },
  "melange-wool-overshirt": { name: "メランジウール オーバーシャツ", description: "Tシャツや薄手ニットの上にきれいに重ねられる、起毛ウールコットンのオーバーシャツ。" },
  "linen-tie-front-blouse": { name: "リネン タイフロントブラウス", description: "柔らかなタイカラーが暖かい日と軽やかな装いに合う、軽いリネンブラウス。" },
  "packable-rope-sun-hat": { name: "折りたためるロープサンハット", description: "平らに折りたためてバッグの中でも形を保つ、つば広のロープサンハット。" },
  "structured-canvas-tote": { name: "ストラクチャード キャンバストート", description: "毎日の必需品が入り、持ちやすい丈夫なキャンバストート。" },
  "lined-leather-utility-sling": { name: "リネン裏地 レザースリングバッグ", description: "使うほど柔らかくなる、リネン裏地の植物タンニン鞣しレザースリング。" },
  "natural-latex-mattress": { name: "天然ラテックス マットレス", description: "バランスのよい支えで安らかな眠りを届ける天然ラテックスマットレス。" },
  "stainless-steel-flask-500ml": { name: "ステンレスボトル 500ml", description: "通勤や小旅行に便利な、コンパクトな500mlステンレスボトル。" },
  "hand-thrown-stoneware-bowl": { name: "手びねり ストーンウェアボウル", description: "傷が目立ちにくく重ねやすい、サテン釉の手びねりストーンウェアボウル。" },
  "stonewashed-linen-bedding-set": { name: "ストーンウォッシュ リネン寝具セット", description: "暖かい夜も蒸れにくい、ストーンウォッシュのリネンコットン寝具セット。" },
  "fsc-oak-desk-tray": { name: "FSCオーク デスクトレイ", description: "鍵や小銭など毎日の小物をひとまとめにするFSCオークのトレイ。" },
  "speckled-stoneware-serving-jug": { name: "斑点釉 ストーンウェアジャグ", description: "食卓にも日常の注ぎにも合うサイズの斑点釉ストーンウェアジャグ。" },
  "brushed-wool-throw-blanket": { name: "起毛ウール スローブランケット", description: "部屋を圧迫せず椅子に暖かさを添える起毛ウールのスロー。" },
  "gentle-green-tea-facial-cleanser": { name: "緑茶 フェイシャルクレンザー", description: "つっぱらずに一日の汚れを落とす、やさしい緑茶フェイシャルクレンザー。" },
  "broad-spectrum-spf50-sunscreen": { name: "SPF50 ブロードスペクトラム日焼け止め", description: "UVAとUVBから軽やかに毎日守る、SPF50ブロードスペクトラムの日焼け止め。" },
  "calming-rosehip-body-wash": { name: "ローズヒップ ボディウォッシュ", description: "すっきり洗い流せて肌を心地よく保つ、落ち着くローズヒップのボディウォッシュ。" },
  "shea-repair-hand-cream": { name: "シア リペアハンドクリーム", description: "タイピングや頻繁な手洗いにも向く、すばやくなじむシアハンドクリーム。" },
  "refillable-bamboo-toothbrush-set": { name: "詰め替え式 竹歯ブラシセット", description: "毛の質を落とさず包装を減らす、詰め替え式の竹歯ブラシセット。" },
  "single-origin-arabica-coffee": { name: "シングルオリジン アラビカコーヒー", description: "なめらかなボディと明るくバランスのよい後味の、少量焙煎アラビカコーヒー。" },
  "jasmine-oolong-tea": { name: "ジャスミン烏龍茶", description: "穏やかな午後の儀式に合う、丸みのある後味の香り高いジャスミン烏龍茶。" },
  "ceremonial-grade-matcha": { name: "セレモニアルグレード抹茶", description: "点てるのにもラテにも合う、なめらかな挽きのセレモニアルグレード抹茶。" },
  "dried-lotus-seed-tea": { name: "乾燥蓮の実茶", description: "カフェインフリーで、柔らかくほのかに甘い後味の蓮の実茶。" },
  "single-origin-cacao-drinking-chocolate": { name: "シングルオリジン カカオドリンクチョコレート", description: "深い果実味とすっきりした苦みの、シングルオリジンのドリンクチョコレート。" },
  "wildflower-honey-jar": { name: "野花はちみつ", description: "花の香りとゆっくりした甘みの、少量生産の野花はちみつ。" },
  "morning-ritual-gift-set": { name: "モーニングリチュアル ギフトセット", description: "ジャスミン烏龍茶、シングルオリジンコーヒー、野花はちみつを一箱に詰めた、贈れる朝のセット。" },
  "home-brew-guide-ebook": { name: "ホームブリューガイド eBook", description: "コーヒー、茶、抹茶の比率を手順で示すダウンロード式ホームブリューガイド。" },
  "linen-starter-set": { name: "リネン スターターセット", description: "リネンの必需品を組み合わせたスターターセット。各アイテムは個別に選べます。" },
  "gift-wrapping-service": { name: "ギフトラッピングサービス", description: "ギフトラッピングサービス。発送前にリネンペーパーでご注文を包みます。" },
};

const de: ProductCopyMap = {
  "linen-mandarin-shirt": { name: "Leinenhemd mit Mandarin-Kragen", description: "Ein atmungsaktives Leinenhemd mit klarem Mandarin-Kragen für gepflegte warme Tage." },
  "organic-cotton-crew-tee": { name: "Bio-Baumwoll-T-Shirt mit Rundhals", description: "Ein mittelschweres Bio-Baumwoll-T-Shirt mit weichem Griff, das Wäsche für Wäsche in Form bleibt." },
  "rigid-indigo-denim-trousers": { name: "Starre Indigo-Denim-Hose", description: "Ein starrer Indigo-Denim mit geradem Bein und durchdachtem, arbeitsbereitem Finish." },
  "melange-wool-overshirt": { name: "Melange-Woll-Overshirt", description: "Ein gebürstetes Woll-Baumwoll-Overshirt, das sauber über T-Shirt oder feinem Strick liegt." },
  "linen-tie-front-blouse": { name: "Leinenbluse mit Bindekragen", description: "Eine leichte Leinenbluse mit weichem Bindekragen für warme Tage und unkomplizierte Eleganz." },
  "packable-rope-sun-hat": { name: "Faltbarer Seil-Sonnenhut", description: "Ein breitkrempiger Seil-Sonnenhut, der flach faltet und in der Tasche seine Form behält." },
  "structured-canvas-tote": { name: "Strukturierte Canvas-Tragetasche", description: "Eine robuste, strukturierte Canvas-Tasche mit Platz für das Tägliche und leichtem Trageprofil." },
  "lined-leather-utility-sling": { name: "Leder-Sling mit Leinenfutter", description: "Ein pflanzlich gegerbter Leder-Sling mit Leinenfutter, der mit dem Tragen weicher wird." },
  "natural-latex-mattress": { name: "Naturlatex-Matratze", description: "Eine stützende Naturlatex-Matratze für ausgewogenen Komfort und ruhige Nächte." },
  "stainless-steel-flask-500ml": { name: "Edelstahlflasche 500 ml", description: "Eine kompakte 500-ml-Edelstahlflasche, bereit für Arbeitsweg und Tagesausflüge." },
  "hand-thrown-stoneware-bowl": { name: "Handgedrehte Steinzeug-Schale", description: "Eine handgedrehte Steinzeug-Schale mit Satin-Glasur, die Spuren verbirgt und sich leicht stapeln lässt." },
  "stonewashed-linen-bedding-set": { name: "Stonewashed Leinen-Bettwäsche-Set", description: "Ein stonewashed Leinen-Baumwoll-Bettwäsche-Set, das durch warme Nächte atmet." },
  "fsc-oak-desk-tray": { name: "FSC-Eichen-Schreibtischtablett", description: "Ein FSC-Eichentablett, das Schlüssel, Münzen und kleine Alltagsdinge an einem Ort hält." },
  "speckled-stoneware-serving-jug": { name: "Gesprenkelter Steinzeug-Krug", description: "Ein gesprenkelter Steinzeug-Krug, bemessen für den Tisch und das tägliche Einschenken." },
  "brushed-wool-throw-blanket": { name: "Gebürstete Wolldecke", description: "Eine gebürstete Wolldecke, die einem Stuhl Wärme gibt, ohne den Raum zu füllen." },
  "gentle-green-tea-facial-cleanser": { name: "Sanfter Grüntee-Gesichtsreiniger", description: "Ein sanfter Grüntee-Gesichtsreiniger, der tägliche Rückstände löst, ohne die Haut spannen zu lassen." },
  "broad-spectrum-spf50-sunscreen": { name: "Breitband-Sonnenschutz SPF 50", description: "Ein Breitband-Sonnenschutz SPF 50 für leichten täglichen Schutz gegen UVA- und UVB-Strahlen." },
  "calming-rosehip-body-wash": { name: "Beruhigendes Hagebutten-Duschgel", description: "Ein beruhigendes Hagebutten-Duschgel, das sauber abspült und die Haut angenehm lässt." },
  "shea-repair-hand-cream": { name: "Shea-Repair-Handcreme", description: "Eine Shea-Handcreme, die schnell genug einzieht für Tippen und häufiges Waschen." },
  "refillable-bamboo-toothbrush-set": { name: "Nachfüllbares Bambus-Zahnbürsten-Set", description: "Ein nachfüllbares Bambus-Zahnbürsten-Set, das Verpackung reduziert, ohne Borstenqualität zu opfern." },
  "single-origin-arabica-coffee": { name: "Single-Origin Arabica-Kaffee", description: "Ein in kleinen Chargen gerösteter Arabica-Kaffee mit glattem Körper und hellem, ausgewogenem Abgang." },
  "jasmine-oolong-tea": { name: "Jasmin-Oolong-Tee", description: "Ein duftender Jasmin-Oolong-Tee mit rundem Abgang für ein ruhiges Nachmittagsritual." },
  "ceremonial-grade-matcha": { name: "Matcha in Zeremonien-Qualität", description: "Ein Matcha in Zeremonien-Qualität mit glattem Mahlgrad, zum Aufschlagen wie für Lattes." },
  "dried-lotus-seed-tea": { name: "Getrockneter Lotussamen-Tee", description: "Ein koffeinfreier Lotussamen-Tee mit weichem, leicht süßem Abgang." },
  "single-origin-cacao-drinking-chocolate": { name: "Single-Origin Kakao-Trinkschokolade", description: "Eine Single-Origin Trinkschokolade mit tiefer Frucht und sauberer, geringer Bitterkeit." },
  "wildflower-honey-jar": { name: "Wildblumenhonig", description: "Ein Wildblumenhonig in kleinen Chargen mit blumigem Aroma und langsamem, honigsüßem Abgang." },
  "morning-ritual-gift-set": { name: "Morgenritual-Geschenkset", description: "Ein schenkfertiges Morgenset: Jasmin-Oolong, Single-Origin Kaffee und Wildblumenhonig in einer Box." },
  "home-brew-guide-ebook": { name: "Home-Brew-Guide eBook", description: "Ein herunterladbarer Home-Brew-Guide mit Schritt-für-Schritt-Verhältnissen für Kaffee, Tee und Matcha." },
  "linen-starter-set": { name: "Leinen-Starter-Set", description: "Ein Starter-Set mit den Leinen-Essentials. Wählen Sie jedes Teil einzeln." },
  "gift-wrapping-service": { name: "Geschenkverpackungs-Service", description: "Ein Geschenkverpackungs-Service: Wir verpacken Ihre Bestellung vor dem Versand in Leinenpapier." },
};

const zh: ProductCopyMap = {
  "linen-mandarin-shirt": { name: "亚麻立领衬衫", description: "透气亚麻衬衫，立领利落，适合温暖天气的精致穿搭。" },
  "organic-cotton-crew-tee": { name: "有机棉圆领T恤", description: "中等克重有机棉T恤，手感柔软，多次洗涤仍保持版型。" },
  "rigid-indigo-denim-trousers": { name: "硬挺靛蓝牛仔裤", description: "硬挺靛蓝牛仔，直筒裤型，做工讲究，适合日常工作穿着。" },
  "melange-wool-overshirt": { name: "混色羊毛衬衫外套", description: "拉绒羊毛棉衬衫外套，叠穿T恤或细针织都利落。" },
  "linen-tie-front-blouse": { name: "亚麻系带领上衣", description: "轻盈亚麻上衣，柔软系带领，适合暖日与轻松造型。" },
  "packable-rope-sun-hat": { name: "可折叠绳编遮阳帽", description: "宽檐绳编遮阳帽，可折平放入包中并保持帽型。" },
  "structured-canvas-tote": { name: "挺括帆布托特包", description: "耐用挺括的帆布托特包，装得下日常所需，携带方便。" },
  "lined-leather-utility-sling": { name: "亚麻内衬皮革斜挎包", description: "植鞣皮革斜挎包，亚麻内衬，越用越柔软。" },
  "natural-latex-mattress": { name: "天然乳胶床垫", description: "支撑均衡的天然乳胶床垫，带来安稳睡眠。" },
  "stainless-steel-flask-500ml": { name: "500ml不锈钢水壶", description: "小巧的500ml不锈钢水壶，适合通勤与短途出行。" },
  "hand-thrown-stoneware-bowl": { name: "手工拉坯炻器碗", description: "手工拉坯炻器碗，缎面釉不易显痕，易于叠放。" },
  "stonewashed-linen-bedding-set": { name: "石洗亚麻床品套装", description: "石洗亚麻棉床品套装，温暖夜晚也透气。" },
  "fsc-oak-desk-tray": { name: "FSC橡木桌面托盘", description: "FSC橡木托盘，把钥匙、硬币和日常小物收在一处。" },
  "speckled-stoneware-serving-jug": { name: "斑点炻器水壶", description: "斑点炻器水壶，大小适合餐桌与日常倒水。" },
  "brushed-wool-throw-blanket": { name: "拉绒羊毛盖毯", description: "拉绒羊毛盖毯，为椅子添暖而不占空间。" },
  "gentle-green-tea-facial-cleanser": { name: "温和绿茶洁面乳", description: "温和绿茶洁面乳，带走日常残留而不紧绷。" },
  "broad-spectrum-spf50-sunscreen": { name: "SPF 50广谱防晒霜", description: "SPF 50广谱防晒霜，轻盈日常防护UVA与UVB。" },
  "calming-rosehip-body-wash": { name: "舒缓玫瑰果沐浴露", description: "舒缓玫瑰果沐浴露，冲洗干净，肌肤舒适。" },
  "shea-repair-hand-cream": { name: "乳木果修护护手霜", description: "乳木果护手霜吸收快，适合打字与频繁洗手。" },
  "refillable-bamboo-toothbrush-set": { name: "可替换头竹牙刷套装", description: "可替换头竹牙刷套装，减少包装而不牺牲刷毛品质。" },
  "single-origin-arabica-coffee": { name: "单品阿拉比卡咖啡", description: "小批量烘焙阿拉比卡咖啡，醇厚顺滑，尾韵明亮平衡。" },
  "jasmine-oolong-tea": { name: "茉莉乌龙茶", description: "芬芳茉莉乌龙茶，尾韵圆润，适合宁静的午后仪式。" },
  "ceremonial-grade-matcha": { name: "茶道级抹茶", description: "茶道级抹茶研磨细腻，适合点茶与拿铁。" },
  "dried-lotus-seed-tea": { name: "干莲子茶", description: "无咖啡因莲子茶，口感柔和，尾韵微甜。" },
  "single-origin-cacao-drinking-chocolate": { name: "单品可可饮用巧克力", description: "单品饮用巧克力，果香浓郁，苦味干净轻柔。" },
  "wildflower-honey-jar": { name: "野花蜂蜜", description: "小批量野花蜂蜜，花香芬芳，甜韵悠长。" },
  "morning-ritual-gift-set": { name: "晨间仪式礼盒", description: "可直接送礼的晨间套装：茉莉乌龙、单品咖啡与野花蜂蜜一盒齐全。" },
  "home-brew-guide-ebook": { name: "家庭冲泡指南电子书", description: "可下载的家庭冲泡指南，含咖啡、茶与抹茶的逐步比例。" },
  "linen-starter-set": { name: "亚麻入门套装", description: "亚麻必备单品入门套装，每件可单独选择。" },
  "gift-wrapping-service": { name: "礼品包装服务", description: "礼品包装服务：发货前我们用亚麻纸为您包装订单。" },
};

const PRODUCT_COPY: Partial<Record<StorefrontLocale, ProductCopyMap>> = { vi, ja, de, zh };

/** Localized demo name/description for a slug, or undefined to keep DB copy. */
export function productCopyFor(slug: string, locale: StorefrontLocale): ProductCopyEntry | undefined {
  return PRODUCT_COPY[locale]?.[slug];
}

/** Slugs with overlay copy in every non-English locale (test pin). */
export function productCopySlugs(locale: StorefrontLocale): string[] {
  return Object.keys(PRODUCT_COPY[locale] ?? {});
}
