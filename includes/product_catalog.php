<?php
/**
 * Katalog naskladňování produktů — JEDINÝ zdroj pravdy pro výčty a skládání
 * názvu/popisu. Základ vznikl jako port naskladňovací Mac appky (macapp/app.py),
 * ale po odstranění importu z appky je CRM autorita pro nově přidané parametry.
 * Používá: products.php (JS dostane json_encode), api/product_create.php
 * (server znovu počítá a validuje), api/export_products_csv.php.
 */

const AFX_APPLE_COLORS = ['Black', 'White', 'Space Black', 'Space Gray', 'Silver', 'Gold', 'Graphite', 'Sierra Blue', 'Pacific Blue', 'Blue', 'Green', 'Alpine Green', 'Pink', 'Purple', 'Deep Purple', 'Red', 'Midnight', 'Starlight', 'Yellow', 'Coral', 'Natural Titanium', 'Blue Titanium', 'White Titanium', 'Black Titanium', 'Desert Titanium', 'Ultramarine', 'Teal', 'Cosmic Orange', 'Mist Blue'];
const AFX_ANDROID_COLORS = ['Black', 'White', 'Blue', 'Green', 'Grey', 'Silver', 'Gold', 'Purple', 'Red'];
const AFX_COMPUTER_COLORS = ['Black', 'White', 'Silver', 'Grey', 'Space Gray', 'Graphite', 'Blue', 'Red'];
const AFX_ACCESSORY_COLORS = ['Black', 'White', 'Grey', 'Silver', 'Transparent', 'Blue', 'Green', 'Pink', 'Purple', 'Red'];
const AFX_ACCESSORY_PROPERTIES = ['ochranný', 'designový', 'vodotěsný', 'průhledný', 'MagSafe', 'odolný', 'slim', 'kožený', 'sportovní', 'univerzální'];
/* Apple Watch — vlastní číselníky. Generická AFX_APPLE_COLORS je paleta iPhonů
   (Sierra Blue, Desert Titanium…), u hodinek by nabízela barvy, které Apple nikdy
   nedělal. Materiál a sklo jdou jen do popisu a parametrů, do názvu ne. */
const AFX_WATCH_SIZES = ['38 mm', '40 mm', '41 mm', '42 mm', '44 mm', '45 mm', '46 mm', '49 mm'];
const AFX_WATCH_CONNECTIVITY = ['GPS', 'GPS + Cellular'];
const AFX_WATCH_CASES = ['Hliník', 'Nerezová ocel', 'Titan', 'Keramika'];
const AFX_WATCH_GLASS = ['Ion-X', 'Safírové'];
const AFX_WATCH_COLORS = ['Silver', 'Space Gray', 'Space Black', 'Graphite', 'Slate',
    'Gold', 'Rose Gold', 'Black', 'Jet Black', 'White', 'Midnight', 'Starlight',
    'Blue', 'Green', 'Pink', 'Red', 'Yellow', 'Orange',
    'Natural Titanium', 'Black Titanium', 'Ceramic White'];
// 16. 11. 2026: 4 a 8 TB (MacBook Pro, Mac mini) a 16 TB (Mac Studio).
const AFX_CAPS = ['16 GB', '32 GB', '64 GB', '128 GB', '256 GB', '512 GB', '1 TB', '2 TB', '4 TB', '8 TB', '16 TB'];
// RAM/jádra mají i telefony, tablety, konzole… — menší hodnoty pro ne-Macy (31.7. rozšířeno)
const AFX_RAMS = ['2 GB', '3 GB', '4 GB', '6 GB', '8 GB', '12 GB', '16 GB', '18 GB', '24 GB', '32 GB', '36 GB', '48 GB', '64 GB', '96 GB', '128 GB', '192 GB', '256 GB', '512 GB'];
// Jádra čipů Apple (CPU / GPU). Zkontrolováno 16. 11. 2026 proti technickým údajům na apple.com,
// v nabídce je každá kombinace, kterou Apple v Macu vyrobil:
//   M1 8 / 7, 8 · M1 Pro 8, 10 / 14, 16 · M1 Max 10 / 24, 32 · M1 Ultra 20 / 48, 64
//   M2 8 / 8, 10 · M2 Pro 10, 12 / 16, 19 · M2 Max 12 / 30, 38 · M2 Ultra 24 / 60, 76
//   M3 8 / 8, 10 · M3 Pro 11, 12 / 14, 18 · M3 Max 14, 16 / 30, 40 · M3 Ultra 28, 32 / 60, 80
//   M4 8, 10 / 8, 10 · M4 Pro 12, 14 / 16, 20 · M4 Max 14, 16 / 32, 40
//   M5 10 / 8, 10 · M5 Pro 15, 18 / 16, 20 · M5 Max 18 / 32, 40 · M5 Ultra 30, 36 / 64, 80
//   M6 10, 12 / 10, 12 · A18 Pro (MacBook Neo) 6 / 5
//   Macy s Intelem: 2, 4, 6, 8, 10, 12, 14, 16, 18, 24 a 28 jader CPU (jádra GPU se u nich nevyplňují).
// Až vyjde nový čip, stačí sem připsat jeho počty jader.
const AFX_CPU_CORES = ['2', '4', '6', '8', '10', '11', '12', '14', '15', '16', '18', '20', '24', '28', '30', '32', '36'];
const AFX_GPU_CORES = ['3', '4', '5', '6', '7', '8', '10', '12', '14', '16', '18', '19', '20', '24', '30', '32', '38', '40', '48', '60', '64', '76', '80'];
const AFX_GRADE_LABELS = ['Nový', 'Zánovní', 'A – jako nové', 'B – mírné stopy', 'C – viditelné opotřebení', 'D – silné opotřebení'];
const AFX_PRODEJNY = [['Karlín', 'karlin'], ['Černá Růže', 'vaclavak']];
const AFX_PROCESSOR_FAMILIES = ['AMD', 'Intel', 'M chip - ARM'];
// Grafické karty pro běžné (ne-Apple) notebooky a PC — nejčastější kusy z bazaru.
// Vlastní hodnoty se přes „✏️ Vlastní…" ukládají do product_catalog_custom a příště
// jsou v nabídce (stejně jako vlastní výrobce/typ/model).
const AFX_GPU_MODELS = [
    'Intel HD Graphics (integrovaná)', 'Intel UHD Graphics (integrovaná)', 'Intel Iris Xe (integrovaná)', 'Intel Arc (integrovaná)',
    'AMD Radeon Graphics (integrovaná)', 'AMD Radeon Vega (integrovaná)',
    'NVIDIA GeForce MX150', 'NVIDIA GeForce MX250', 'NVIDIA GeForce MX350', 'NVIDIA GeForce MX450',
    'NVIDIA GeForce GTX 1050', 'NVIDIA GeForce GTX 1050 Ti', 'NVIDIA GeForce GTX 1650', 'NVIDIA GeForce GTX 1660 Ti',
    'NVIDIA GeForce RTX 2060', 'NVIDIA GeForce RTX 2070', 'NVIDIA GeForce RTX 2080',
    'NVIDIA GeForce RTX 3050', 'NVIDIA GeForce RTX 3060', 'NVIDIA GeForce RTX 3070', 'NVIDIA GeForce RTX 3080',
    'NVIDIA GeForce RTX 4050', 'NVIDIA GeForce RTX 4060', 'NVIDIA GeForce RTX 4070', 'NVIDIA GeForce RTX 4080', 'NVIDIA GeForce RTX 4090',
    'NVIDIA GeForce RTX 5060', 'NVIDIA GeForce RTX 5070', 'NVIDIA GeForce RTX 5080', 'NVIDIA GeForce RTX 5090',
    'AMD Radeon RX 5500M', 'AMD Radeon RX 6600M', 'AMD Radeon RX 6700M', 'AMD Radeon RX 7600S', 'AMD Radeon RX 7700S',
];

const AFX_PROCESSORS_AMD = [
    'AMD A4 / A6 / A8 / A10 (2010–2016)',
    'AMD FX-4000 / FX-6000 / FX-8000 (2011–2016)',
    'AMD Ryzen 3 1000 (Zen, 2017)',
    'AMD Ryzen 5 1000 (Zen, 2017)',
    'AMD Ryzen 7 1000 (Zen, 2017)',
    'AMD Ryzen 3 2000 (Zen+, 2018)',
    'AMD Ryzen 5 2000 (Zen+, 2018)',
    'AMD Ryzen 7 2000 (Zen+, 2018)',
    'AMD Ryzen 3 3000 (Zen 2, 2019)',
    'AMD Ryzen 5 3000 (Zen 2, 2019)',
    'AMD Ryzen 7 3000 (Zen 2, 2019)',
    'AMD Ryzen 9 3000 (Zen 2, 2019)',
    'AMD Ryzen 3 4000U/H (Zen 2, 2020)',
    'AMD Ryzen 5 4000U/H (Zen 2, 2020)',
    'AMD Ryzen 7 4000U/H (Zen 2, 2020)',
    'AMD Ryzen 3 5000 (Zen 3, 2020/2021)',
    'AMD Ryzen 5 5000 (Zen 3, 2020/2021)',
    'AMD Ryzen 7 5000 (Zen 3, 2020/2021)',
    'AMD Ryzen 9 5000 (Zen 3, 2020/2021)',
    'AMD Ryzen 5 6000U/H (Zen 3+, 2022)',
    'AMD Ryzen 7 6000U/H (Zen 3+, 2022)',
    'AMD Ryzen 9 6000U/H (Zen 3+, 2022)',
    'AMD Ryzen 5 7000 (Zen 4, 2022/2023)',
    'AMD Ryzen 7 7000 (Zen 4, 2022/2023)',
    'AMD Ryzen 9 7000 (Zen 4, 2022/2023)',
    'AMD Ryzen 5 8000G/U/H (Zen 4, 2024)',
    'AMD Ryzen 7 8000G/U/H (Zen 4, 2024)',
    'AMD Ryzen 9 8000G/U/H (Zen 4, 2024)',
    'AMD Ryzen AI 300 (Zen 5, 2024+)',
    'AMD Ryzen 5 9000 (Zen 5, 2024+)',
    'AMD Ryzen 7 9000 (Zen 5, 2024+)',
    'AMD Ryzen 9 9000 (Zen 5, 2024+)',
];
const AFX_PROCESSORS_INTEL = [
    'Intel Core i3 (1. generace / 2010)',
    'Intel Core i5 (1. generace / 2010)',
    'Intel Core i7 (1. generace / 2010)',
    'Intel Core i3 (2. generace / Sandy Bridge)',
    'Intel Core i5 (2. generace / Sandy Bridge)',
    'Intel Core i7 (2. generace / Sandy Bridge)',
    'Intel Core i3 (3. generace / Ivy Bridge)',
    'Intel Core i5 (3. generace / Ivy Bridge)',
    'Intel Core i7 (3. generace / Ivy Bridge)',
    'Intel Core i3 (4. generace / Haswell)',
    'Intel Core i5 (4. generace / Haswell)',
    'Intel Core i7 (4. generace / Haswell)',
    'Intel Core i3 (5. generace / Broadwell)',
    'Intel Core i5 (5. generace / Broadwell)',
    'Intel Core i7 (5. generace / Broadwell)',
    'Intel Core i3 (6. generace / Skylake)',
    'Intel Core i5 (6. generace / Skylake)',
    'Intel Core i7 (6. generace / Skylake)',
    'Intel Core i3 (7. generace / Kaby Lake)',
    'Intel Core i5 (7. generace / Kaby Lake)',
    'Intel Core i7 (7. generace / Kaby Lake)',
    'Intel Core i3 (8. generace / Coffee Lake)',
    'Intel Core i5 (8. generace / Coffee Lake)',
    'Intel Core i7 (8. generace / Coffee Lake)',
    'Intel Core i9 (8. generace / Coffee Lake)',
    'Intel Core i3 (9. generace / Coffee Lake Refresh)',
    'Intel Core i5 (9. generace / Coffee Lake Refresh)',
    'Intel Core i7 (9. generace / Coffee Lake Refresh)',
    'Intel Core i9 (9. generace / Coffee Lake Refresh)',
    'Intel Core i3 (10. generace / Ice Lake nebo Comet Lake)',
    'Intel Core i5 (10. generace / Ice Lake nebo Comet Lake)',
    'Intel Core i7 (10. generace / Ice Lake nebo Comet Lake)',
    'Intel Core i9 (10. generace / Comet Lake)',
    'Intel Core i3 (11. generace / Tiger Lake)',
    'Intel Core i5 (11. generace / Tiger Lake)',
    'Intel Core i7 (11. generace / Tiger Lake)',
    'Intel Core i9 (11. generace / Rocket Lake)',
    'Intel Core i3 (12. generace / Alder Lake)',
    'Intel Core i5 (12. generace / Alder Lake)',
    'Intel Core i7 (12. generace / Alder Lake)',
    'Intel Core i9 (12. generace / Alder Lake)',
    'Intel Core i3 (13. generace / Raptor Lake)',
    'Intel Core i5 (13. generace / Raptor Lake)',
    'Intel Core i7 (13. generace / Raptor Lake)',
    'Intel Core i9 (13. generace / Raptor Lake)',
    'Intel Core i3 (14. generace / Raptor Lake Refresh)',
    'Intel Core i5 (14. generace / Raptor Lake Refresh)',
    'Intel Core i7 (14. generace / Raptor Lake Refresh)',
    'Intel Core i9 (14. generace / Raptor Lake Refresh)',
    'Intel Core Ultra 5 (Series 1 / Meteor Lake)',
    'Intel Core Ultra 7 (Series 1 / Meteor Lake)',
    'Intel Core Ultra 9 (Series 1 / Meteor Lake)',
    'Intel Core Ultra 5 200 (Lunar/Arrow Lake)',
    'Intel Core Ultra 7 200 (Lunar/Arrow Lake)',
    'Intel Core Ultra 9 200 (Lunar/Arrow Lake)',
];
const AFX_PROCESSORS_M_ARM = [
    'Apple M1 (2020)',
    'Apple M1 Pro (2021)',
    'Apple M1 Max (2021)',
    'Apple M1 Ultra (2022)',
    'Apple M2 (2022)',
    'Apple M2 Pro (2023)',
    'Apple M2 Max (2023)',
    'Apple M2 Ultra (2023)',
    'Apple M3 (2023)',
    'Apple M3 Pro (2023)',
    'Apple M3 Max (2023)',
    'Apple M3 Ultra (2025)',
    'Apple M4 (2024)',
    'Apple M4 Pro (2024)',
    'Apple M4 Max (2024)',
    'Apple M5 (2025+)',
    'Apple M5 Pro (2026)',
    'Apple M5 Max (2026)',
    'Apple M5 Ultra (2026)',
    'Apple M6 (2026)',
    'A18 Pro (2026)',   // MacBook Neo; v názvu se zobrazí jako „Apple A18 Pro (2026)"
];

const AFX_IPHONES = ['iPhone 6s', 'iPhone 7', 'iPhone 7 Plus', 'iPhone 8', 'iPhone 8 Plus', 'iPhone X', 'iPhone XR', 'iPhone XS', 'iPhone XS Max', 'iPhone 11', 'iPhone 11 Pro', 'iPhone 11 Pro Max', 'iPhone 12 mini', 'iPhone 12', 'iPhone 12 Pro', 'iPhone 12 Pro Max', 'iPhone 13 mini', 'iPhone 13', 'iPhone 13 Pro', 'iPhone 13 Pro Max', 'iPhone 14', 'iPhone 14 Plus', 'iPhone 14 Pro', 'iPhone 14 Pro Max', 'iPhone 15', 'iPhone 15 Plus', 'iPhone 15 Pro', 'iPhone 15 Pro Max', 'iPhone 16', 'iPhone 16 Plus', 'iPhone 16 Pro', 'iPhone 16 Pro Max', 'iPhone 17', 'iPhone 17 Pro', 'iPhone 17 Pro Max', 'iPhone SE 2020', 'iPhone SE 2022'];
const AFX_IPADS = ['iPad 9', 'iPad 10', 'iPad 11', 'iPad mini 6', 'iPad mini 7', 'iPad Air 4', 'iPad Air 5', 'iPad Air 11″', 'iPad Air 13″', 'iPad Pro 11″', 'iPad Pro 12,9″', 'iPad Pro 13″'];
const AFX_MACBOOKS_AIR = [
    'MacBook Air 13″ (2017) Intel', 'MacBook Air 13″ (2018) Intel', 'MacBook Air 13″ (2019) Intel', 'MacBook Air 13″ (2020) Intel',
    'MacBook Air 13″ M1 (2020)', 'MacBook Air 13″ M2 (2022)', 'MacBook Air 15″ M2 (2023)',
    'MacBook Air 13″ M3 (2024)', 'MacBook Air 15″ M3 (2024)', 'MacBook Air 13″ M4 (2025)', 'MacBook Air 15″ M4 (2025)',
    'MacBook Air 13″ M5 (2026)', 'MacBook Air 15″ M5 (2026)',
];
const AFX_MACBOOKS_NEO = ['MacBook Neo 13″ (2026)'];
const AFX_MACBOOKS_PRO = [
    'MacBook Pro 13″ (2015) Intel', 'MacBook Pro 13″ (2016) Intel', 'MacBook Pro 13″ (2017) Intel', 'MacBook Pro 13″ (2018) Intel', 'MacBook Pro 13″ (2019) Intel', 'MacBook Pro 13″ (2020) Intel',
    'MacBook Pro 15″ (2015) Intel', 'MacBook Pro 15″ (2016) Intel', 'MacBook Pro 15″ (2017) Intel', 'MacBook Pro 15″ (2018) Intel', 'MacBook Pro 15″ (2019) Intel', 'MacBook Pro 16″ (2019) Intel',
    'MacBook Pro 13″ M1 (2020)', 'MacBook Pro 13″ M2 (2022)',
    'MacBook Pro 14″ M1 Pro (2021)', 'MacBook Pro 14″ M1 Max (2021)', 'MacBook Pro 16″ M1 Pro (2021)', 'MacBook Pro 16″ M1 Max (2021)',
    'MacBook Pro 14″ M2 Pro (2023)', 'MacBook Pro 14″ M2 Max (2023)', 'MacBook Pro 16″ M2 Pro (2023)', 'MacBook Pro 16″ M2 Max (2023)',
    'MacBook Pro 14″ M3 (2023)', 'MacBook Pro 14″ M3 Pro (2023)', 'MacBook Pro 14″ M3 Max (2023)', 'MacBook Pro 16″ M3 Pro (2023)', 'MacBook Pro 16″ M3 Max (2023)',
    'MacBook Pro 14″ M4 (2024)', 'MacBook Pro 14″ M4 Pro (2024)', 'MacBook Pro 14″ M4 Max (2024)', 'MacBook Pro 16″ M4 Pro (2024)', 'MacBook Pro 16″ M4 Max (2024)',
    'MacBook Pro 14″ M5 (2025)',
    'MacBook Pro 14″ M5 Pro (2026)', 'MacBook Pro 14″ M5 Max (2026)', 'MacBook Pro 16″ M5 Pro (2026)', 'MacBook Pro 16″ M5 Max (2026)',
    'MacBook Pro 14″ M6 (2026)',
];
const AFX_IMACS = [
    'iMac 21,5″ (2012) Intel', 'iMac 27″ (2012) Intel', 'iMac 21,5″ (2013) Intel', 'iMac 27″ (2013) Intel',
    'iMac 21,5″ (2014) Intel', 'iMac 27″ Retina 5K (2014) Intel', 'iMac 21,5″ (2015) Intel', 'iMac 27″ Retina 5K (2015) Intel',
    'iMac 21,5″ (2017) Intel', 'iMac 27″ Retina 5K (2017) Intel', 'iMac 21,5″ (2019) Intel', 'iMac 27″ Retina 5K (2019) Intel',
    'iMac 27″ Retina 5K (2020) Intel', 'iMac 24″ M1 (2021)', 'iMac 24″ M3 (2023)', 'iMac 24″ M4 (2024)', 'iMac 24″ M6 (2026)',
];
const AFX_MAC_MINI = [
    'Mac mini (2010) Intel', 'Mac mini (2011) Intel', 'Mac mini (2012) Intel', 'Mac mini (2014) Intel',
    'Mac mini (2018) Intel', 'Mac mini M1 (2020)', 'Mac mini M2 (2023)', 'Mac mini M2 Pro (2023)',
    'Mac mini M4 (2024)', 'Mac mini M4 Pro (2024)', 'Mac mini M6 (2026)', 'Mac mini M5 Pro (2026)',
];
const AFX_MAC_STUDIO = [
    'Mac Studio M1 Max (2022)', 'Mac Studio M1 Ultra (2022)', 'Mac Studio M2 Max (2023)',
    'Mac Studio M2 Ultra (2023)', 'Mac Studio M4 Max (2025)', 'Mac Studio M3 Ultra (2025)',
    'Mac Studio M5 Max (2026)', 'Mac Studio M5 Ultra (2026)',
];
const AFX_MAC_PRO = [
    'Mac Pro (2010) Intel', 'Mac Pro (2012) Intel', 'Mac Pro (2013) Intel',
    'Mac Pro (2019) Intel', 'Mac Pro M2 Ultra (2023)',
];
const AFX_APPLE_WATCHES = [
    'Apple Watch Series 3', 'Apple Watch Series 4', 'Apple Watch Series 5', 'Apple Watch Series 6',
    'Apple Watch SE (1. gen)', 'Apple Watch Series 7', 'Apple Watch Series 8', 'Apple Watch Ultra',
    'Apple Watch SE (2. gen)', 'Apple Watch Series 9', 'Apple Watch Ultra 2', 'Apple Watch Series 10',
    'Apple Watch Series 11', 'Apple Watch Ultra 3', 'Apple Watch SE (3. gen)',
    'Apple Watch Series 12', 'Apple Watch Ultra 4',
];
const AFX_AIRPODS = [
    'AirPods (2. generace)', 'AirPods (3. generace)', 'AirPods (4. generace)',
    'AirPods Pro (1. generace)', 'AirPods Pro (2. generace)', 'AirPods Max',
];
const AFX_APPLE_TV = ['Apple TV HD', 'Apple TV 4K (1. generace)', 'Apple TV 4K (2. generace)', 'Apple TV 4K (3. generace)'];
const AFX_HOMEPODS = ['HomePod (1. generace)', 'HomePod mini', 'HomePod (2. generace)'];

const AFX_BRAND_MODELS = [
    'Samsung' => [
        'Telefon' => [
            'Galaxy S II', 'Galaxy S III', 'Galaxy S4', 'Galaxy S5', 'Galaxy S6', 'Galaxy S6 edge',
            'Galaxy S7', 'Galaxy S7 edge', 'Galaxy S8', 'Galaxy S8+', 'Galaxy S9', 'Galaxy S9+',
            'Galaxy S10e', 'Galaxy S10', 'Galaxy S10+', 'Galaxy S10 5G', 'Galaxy S20', 'Galaxy S20+',
            'Galaxy S20 Ultra', 'Galaxy S20 FE', 'Galaxy S21', 'Galaxy S21+', 'Galaxy S21 Ultra',
            'Galaxy S21 FE', 'Galaxy S22', 'Galaxy S22+', 'Galaxy S22 Ultra', 'Galaxy S23',
            'Galaxy S23+', 'Galaxy S23 Ultra', 'Galaxy S23 FE', 'Galaxy S24', 'Galaxy S24+',
            'Galaxy S24 Ultra', 'Galaxy S24 FE', 'Galaxy S25', 'Galaxy S25+', 'Galaxy S25 Ultra',
            'Galaxy Note 8', 'Galaxy Note 9', 'Galaxy Note 10', 'Galaxy Note 10+', 'Galaxy Note 20',
            'Galaxy Note 20 Ultra', 'Galaxy Z Fold', 'Galaxy Z Fold2', 'Galaxy Z Fold3',
            'Galaxy Z Fold4', 'Galaxy Z Fold5', 'Galaxy Z Fold6', 'Galaxy Z Flip', 'Galaxy Z Flip3',
            'Galaxy Z Flip4', 'Galaxy Z Flip5', 'Galaxy Z Flip6', 'Galaxy A3', 'Galaxy A5',
            'Galaxy A7', 'Galaxy A8', 'Galaxy A10', 'Galaxy A12', 'Galaxy A13', 'Galaxy A14',
            'Galaxy A15', 'Galaxy A16', 'Galaxy A20e', 'Galaxy A21s', 'Galaxy A22', 'Galaxy A23',
            'Galaxy A25', 'Galaxy A30s', 'Galaxy A31', 'Galaxy A32', 'Galaxy A33', 'Galaxy A34',
            'Galaxy A35', 'Galaxy A40', 'Galaxy A41', 'Galaxy A42', 'Galaxy A50', 'Galaxy A51',
            'Galaxy A52', 'Galaxy A52s', 'Galaxy A53', 'Galaxy A54', 'Galaxy A55', 'Galaxy A56',
            'Galaxy A70', 'Galaxy A71', 'Galaxy A72', 'Galaxy A73', 'Galaxy M21', 'Galaxy M31',
            'Galaxy M51', 'Galaxy M52', 'Galaxy M53', 'Galaxy M54',
        ],
        'Tablet' => [
            'Galaxy Tab 2', 'Galaxy Tab 3', 'Galaxy Tab 4', 'Galaxy Tab A 8.0', 'Galaxy Tab A 10.1',
            'Galaxy Tab A7', 'Galaxy Tab A7 Lite', 'Galaxy Tab A8', 'Galaxy Tab A9', 'Galaxy Tab A9+',
            'Galaxy Tab Active 2', 'Galaxy Tab Active 3', 'Galaxy Tab Active4 Pro', 'Galaxy Tab Active5',
            'Galaxy Tab S', 'Galaxy Tab S2', 'Galaxy Tab S3', 'Galaxy Tab S4', 'Galaxy Tab S5e',
            'Galaxy Tab S6', 'Galaxy Tab S6 Lite', 'Galaxy Tab S7', 'Galaxy Tab S7+', 'Galaxy Tab S7 FE',
            'Galaxy Tab S8', 'Galaxy Tab S8+', 'Galaxy Tab S8 Ultra', 'Galaxy Tab S9', 'Galaxy Tab S9+',
            'Galaxy Tab S9 Ultra', 'Galaxy Tab S9 FE', 'Galaxy Tab S9 FE+', 'Galaxy Tab S10+',
            'Galaxy Tab S10 Ultra',
        ],
        'Notebook' => ['Galaxy Book Flex2 (2021)', 'Galaxy Book Ion2 (2021)', 'Galaxy Book Pro (2021)', 'Galaxy Book Pro 360 (2021)', 'Galaxy Book2 (2022)', 'Galaxy Book2 360 (2022)', 'Galaxy Book2 Pro (2022)', 'Galaxy Book2 Pro 360 (2022)', 'Galaxy Book3 (2023)', 'Galaxy Book3 360 (2023)', 'Galaxy Book3 Pro (2023)', 'Galaxy Book3 Pro 360 (2023)', 'Galaxy Book3 Ultra (2023)', 'Galaxy Book4 (2024)', 'Galaxy Book4 360 (2024)', 'Galaxy Book4 Pro (2024)', 'Galaxy Book4 Pro 360 (2024)', 'Galaxy Book4 Ultra (2024)', 'Galaxy Book4 Edge (2024)', 'Galaxy Book5 Pro (2025)', 'Galaxy Book5 Pro 360 (2025)', 'Galaxy Chromebook 2 (2021)'],
        'Hodinky' => ['Galaxy Gear', 'Gear S2', 'Gear S3', 'Galaxy Watch', 'Galaxy Watch Active', 'Galaxy Watch Active2', 'Galaxy Watch3', 'Galaxy Watch4', 'Galaxy Watch4 Classic', 'Galaxy Watch5', 'Galaxy Watch5 Pro', 'Galaxy Watch6', 'Galaxy Watch6 Classic', 'Galaxy Watch7', 'Galaxy Watch Ultra', 'Galaxy Fit', 'Galaxy Fit2', 'Galaxy Fit3'],
        'Sluchátka' => ['Galaxy Buds', 'Galaxy Buds+', 'Galaxy Buds Live', 'Galaxy Buds Pro', 'Galaxy Buds2', 'Galaxy Buds2 Pro', 'Galaxy Buds FE', 'Galaxy Buds3', 'Galaxy Buds3 Pro'],
    ],
    'Xiaomi' => [
        'Telefon' => [
            'Mi 8', 'Mi 8 Lite', 'Mi 9', 'Mi 9T', 'Mi 9T Pro', 'Mi 10', 'Mi 10T', 'Mi 10T Pro',
            'Mi 11', 'Mi 11 Lite', 'Mi 11 Ultra', 'Xiaomi 11T', 'Xiaomi 11T Pro', 'Xiaomi 12',
            'Xiaomi 12 Pro', 'Xiaomi 12T', 'Xiaomi 12T Pro', 'Xiaomi 13', 'Xiaomi 13 Pro',
            'Xiaomi 13T', 'Xiaomi 13T Pro', 'Xiaomi 14', 'Xiaomi 14 Ultra', 'Xiaomi 14T',
            'Xiaomi 14T Pro', 'Xiaomi 15', 'Xiaomi 15 Ultra', 'Mi Mix 2', 'Mi Mix 3', 'Mi Mix Fold',
            'Xiaomi Mix Fold 2', 'Xiaomi Mix Fold 3', 'Poco F1', 'Poco F2 Pro', 'Poco F3',
            'Poco F4', 'Poco F5', 'Poco F5 Pro', 'Poco F6', 'Poco F6 Pro', 'Poco X3',
            'Poco X3 Pro', 'Poco X4 Pro', 'Poco X5', 'Poco X5 Pro', 'Poco X6', 'Poco X6 Pro',
            'Redmi Note 7', 'Redmi Note 8', 'Redmi Note 8 Pro', 'Redmi Note 9', 'Redmi Note 9 Pro',
            'Redmi Note 10', 'Redmi Note 10 Pro', 'Redmi Note 11', 'Redmi Note 11 Pro',
            'Redmi Note 12', 'Redmi Note 12 Pro', 'Redmi Note 13', 'Redmi Note 13 Pro',
            'Redmi Note 14', 'Redmi Note 14 Pro', 'Redmi 9', 'Redmi 10', 'Redmi 12',
            'Redmi 13', 'Redmi 14C',
        ],
        'Tablet' => ['Mi Pad 4', 'Mi Pad 4 Plus', 'Xiaomi Pad 5', 'Xiaomi Pad 5 Pro', 'Xiaomi Pad 6', 'Xiaomi Pad 6 Pro', 'Xiaomi Pad 6S Pro', 'Xiaomi Pad 7', 'Xiaomi Pad 7 Pro', 'Redmi Pad', 'Redmi Pad SE', 'Redmi Pad Pro'],
        'Hodinky' => ['Mi Watch', 'Mi Watch Lite', 'Xiaomi Watch S1', 'Xiaomi Watch S1 Active', 'Xiaomi Watch S3', 'Xiaomi Watch 2', 'Xiaomi Watch 2 Pro', 'Xiaomi Smart Band 6', 'Xiaomi Smart Band 7', 'Xiaomi Smart Band 8', 'Xiaomi Smart Band 9', 'Redmi Watch 2 Lite', 'Redmi Watch 3', 'Redmi Watch 4', 'Redmi Watch 5'],
    ],
    'Asus' => [
        'Telefon' => ['Zenfone 4', 'Zenfone 5', 'Zenfone 5Z', 'Zenfone 6', 'Zenfone 7', 'Zenfone 7 Pro', 'Zenfone 8', 'Zenfone 8 Flip', 'Zenfone 9', 'Zenfone 10', 'Zenfone 11 Ultra', 'ROG Phone', 'ROG Phone II', 'ROG Phone 3', 'ROG Phone 5', 'ROG Phone 6', 'ROG Phone 7', 'ROG Phone 8', 'ROG Phone 9'],
        'Tablet' => ['Transformer Pad TF300', 'Transformer Book T100', 'ZenPad 8', 'ZenPad 10', 'VivoTab', 'ROG Flow Z13'],
        'Notebook' => ['ZenBook 13 UX325 (2020)', 'ZenBook 14 UX425 (2020)', 'Zenbook 14 OLED UX3402 (2022)', 'Zenbook 14 OLED UX3405 (2024)', 'Zenbook S 13 OLED UX5304 (2023)', 'Zenbook S 14 UX5406 (2024)', 'Zenbook Pro 14 Duo UX8402 (2022)', 'Zenbook Duo UX8406 (2024)', 'Vivobook 14 X1404 (2023)', 'Vivobook 15 X1504 (2023)', 'Vivobook S 14 OLED K5404 (2023)', 'Vivobook S 15 OLED K5504 (2023)', 'Vivobook Pro 15 OLED K6502 (2023)', 'ExpertBook B9 B9400 (2021)', 'ExpertBook B9 B9403 (2023)', 'TUF Gaming A15 FA506 (2020)', 'TUF Gaming A15 FA507 (2022)', 'TUF Gaming A15 FA507N (2023)', 'TUF Gaming F15 FX506 (2020)', 'TUF Gaming F15 FX507 (2022)', 'ROG Zephyrus G14 GA401 (2020)', 'ROG Zephyrus G14 GA402 (2022)', 'ROG Zephyrus G16 GU603 (2023)', 'ROG Zephyrus G16 GU605 (2024)', 'ROG Strix G15 G513 (2021)', 'ROG Strix G16 G614 (2023)', 'ROG Strix Scar 16 G634 (2023)', 'ProArt Studiobook 16 OLED H7604 (2023)'],
        'Počítač' => ['ROG Strix G10', 'ROG Strix G15DK', 'ROG Strix G16CHR', 'ROG G20', 'ROG G22CH', 'ProArt Station', 'ExpertCenter', 'ASUS Mini PC PN50', 'ASUS Mini PC PN64'],
    ],
    'Doogee' => [
        'Telefon' => ['Doogee S40', 'Doogee S41', 'Doogee S55', 'Doogee S58 Pro', 'Doogee S59 Pro', 'Doogee S68 Pro', 'Doogee S86', 'Doogee S88 Pro', 'Doogee S89 Pro', 'Doogee S95 Pro', 'Doogee S96 Pro', 'Doogee S98', 'Doogee S98 Pro', 'Doogee S99', 'Doogee S100', 'Doogee S110', 'Doogee S118', 'Doogee V10', 'Doogee V20', 'Doogee V30', 'Doogee V30T', 'Doogee V31GT', 'Doogee V Max', 'Doogee N30', 'Doogee N40 Pro', 'Doogee N50', 'Doogee N55'],
    ],
    'Honor' => [
        'Telefon' => ['Honor 8', 'Honor 9', 'Honor 10', 'Honor 20', 'Honor 20 Pro', 'Honor 30', 'Honor 50', 'Honor 70', 'Honor 90', 'Honor 200', 'Honor 200 Pro', 'Honor Magic4 Pro', 'Honor Magic5 Pro', 'Honor Magic6 Pro', 'Honor Magic V2', 'Honor Magic V3', 'Honor X6', 'Honor X7', 'Honor X8', 'Honor X9', 'Honor X50', 'Honor X60', 'Honor Play', 'Honor View 10', 'Honor View 20'],
        'Tablet' => ['Honor Pad 5', 'Honor Pad 6', 'Honor Pad 7', 'Honor Pad 8', 'Honor Pad 9', 'Honor Pad X8', 'Honor Pad X9', 'Honor MagicPad 2'],
        'Notebook' => ['MagicBook 14 (2020)', 'MagicBook 14 (2021)', 'MagicBook 14 (2022)', 'MagicBook 14 (2023)', 'MagicBook 14 Pro (2023)', 'MagicBook 15 (2020)', 'MagicBook 15 (2021)', 'MagicBook 16 (2021)', 'MagicBook 16 Pro (2021)', 'MagicBook X14 (2022)', 'MagicBook X14 (2023)', 'MagicBook X14 (2024)', 'MagicBook X15 (2022)', 'MagicBook X16 (2024)', 'MagicBook Art 14 (2024)'],
    ],
    'Huawei' => [
        'Telefon' => ['Huawei P8', 'Huawei P9', 'Huawei P10', 'Huawei P20', 'Huawei P20 Pro', 'Huawei P30', 'Huawei P30 Pro', 'Huawei P40', 'Huawei P40 Pro', 'Huawei P50 Pro', 'Huawei P60 Pro', 'Huawei Pura 70', 'Huawei Pura 70 Pro', 'Huawei Mate 8', 'Huawei Mate 9', 'Huawei Mate 10 Pro', 'Huawei Mate 20', 'Huawei Mate 20 Pro', 'Huawei Mate 30 Pro', 'Huawei Mate 40 Pro', 'Huawei Mate 50 Pro', 'Huawei Mate 60 Pro', 'Huawei Nova 5T', 'Huawei Nova 9', 'Huawei Nova 10', 'Huawei Nova 11', 'Huawei Nova 12', 'Huawei Y6', 'Huawei Y7', 'Huawei Y9'],
        'Tablet' => ['MediaPad M3', 'MediaPad M5', 'MediaPad T3', 'MediaPad T5', 'MatePad 10.4', 'MatePad 11', 'MatePad 11.5', 'MatePad Pro 10.8', 'MatePad Pro 11', 'MatePad Pro 12.6', 'MatePad Pro 13.2'],
        'Notebook' => ['MateBook D 14 (2020)', 'MateBook D 14 (2021)', 'MateBook D 14 (2022)', 'MateBook D 14 (2023)', 'MateBook D 14 (2024)', 'MateBook D 15 (2020)', 'MateBook D 15 (2021)', 'MateBook D 15 (2022)', 'MateBook D 16 (2022)', 'MateBook D 16 (2024)', 'MateBook 13 (2020)', 'MateBook 14 (2020)', 'MateBook 14 (2021)', 'MateBook 14 (2022)', 'MateBook 14 (2024)', 'MateBook X Pro (2020)', 'MateBook X Pro (2021)', 'MateBook X Pro (2022)', 'MateBook X Pro (2023)', 'MateBook X Pro (2024)', 'MateBook 16 (2021)', 'MateBook 16s (2022)', 'MateBook E (2022)'],
        'Hodinky' => ['Huawei Watch', 'Huawei Watch 2', 'Huawei Watch GT', 'Huawei Watch GT 2', 'Huawei Watch GT 2 Pro', 'Huawei Watch GT 3', 'Huawei Watch GT 4', 'Huawei Watch GT 5', 'Huawei Watch 3', 'Huawei Watch 4', 'Huawei Watch Fit', 'Huawei Watch Fit 2', 'Huawei Watch Fit 3'],
    ],
    'Motorola' => [
        'Telefon' => ['Moto G', 'Moto G2', 'Moto G3', 'Moto G4', 'Moto G5', 'Moto G6', 'Moto G7', 'Moto G8', 'Moto G9', 'Moto G10', 'Moto G20', 'Moto G30', 'Moto G50', 'Moto G60', 'Moto G72', 'Moto G73', 'Moto G84', 'Moto G85', 'Moto E', 'Moto E4', 'Moto E5', 'Moto E6', 'Moto E7', 'Moto E13', 'Moto E22', 'Moto X', 'Moto X Style', 'Moto X4', 'Moto Z', 'Moto Z2 Play', 'Moto Z3 Play', 'Motorola Edge', 'Motorola Edge 20', 'Motorola Edge 30', 'Motorola Edge 40', 'Motorola Edge 50', 'Razr 2019', 'Razr 5G', 'Razr 40', 'Razr 40 Ultra', 'Razr 50', 'Razr 50 Ultra'],
        'Tablet' => ['Moto Tab G20', 'Moto Tab G62', 'Moto Tab G70', 'Moto Tab G84', 'Moto Tab G85'],
    ],
    'Nokia' => [
        'Telefon' => ['Nokia Lumia 520', 'Nokia Lumia 630', 'Nokia Lumia 735', 'Nokia Lumia 830', 'Nokia Lumia 930', 'Nokia 1', 'Nokia 2', 'Nokia 3', 'Nokia 5', 'Nokia 6', 'Nokia 7 Plus', 'Nokia 8', 'Nokia 8 Sirocco', 'Nokia 9 PureView', 'Nokia C20', 'Nokia C21', 'Nokia C30', 'Nokia C32', 'Nokia G10', 'Nokia G11', 'Nokia G20', 'Nokia G21', 'Nokia G22', 'Nokia G42', 'Nokia X10', 'Nokia X20', 'Nokia X30', 'Nokia XR20', 'Nokia XR21'],
        'Tablet' => ['Nokia N1', 'Nokia T10', 'Nokia T20', 'Nokia T21'],
    ],
    'Lenovo' => [
        'Telefon' => ['Lenovo K5', 'Lenovo K6', 'Lenovo K8 Note', 'Lenovo K10 Note', 'Lenovo P2', 'Lenovo Z5', 'Lenovo Z6 Pro', 'Lenovo Legion Phone Duel', 'Lenovo Legion Phone Duel 2'],
        'Tablet' => ['Lenovo Tab M7', 'Lenovo Tab M8', 'Lenovo Tab M9', 'Lenovo Tab M10', 'Lenovo Tab M11', 'Lenovo Tab P10', 'Lenovo Tab P11', 'Lenovo Tab P11 Pro', 'Lenovo Tab P12', 'Lenovo Tab P12 Pro', 'Lenovo Yoga Tab 3', 'Lenovo Yoga Tab 11', 'Lenovo Yoga Tab 13', 'Lenovo Legion Tab', 'Lenovo IdeaTab'],
        'Notebook' => ['ThinkPad T14 Gen 1 (2020)', 'ThinkPad T14 Gen 2 (2021)', 'ThinkPad T14 Gen 3 (2022)', 'ThinkPad T14 Gen 4 (2023)', 'ThinkPad T14 Gen 5 (2024)', 'ThinkPad T14s Gen 1 (2020)', 'ThinkPad T14s Gen 2 (2021)', 'ThinkPad T14s Gen 3 (2022)', 'ThinkPad T14s Gen 4 (2023)', 'ThinkPad T14s Gen 5 (2024)', 'ThinkPad T16 Gen 1 (2022)', 'ThinkPad T16 Gen 2 (2023)', 'ThinkPad T16 Gen 3 (2024)', 'ThinkPad X1 Carbon Gen 8 (2020)', 'ThinkPad X1 Carbon Gen 9 (2021)', 'ThinkPad X1 Carbon Gen 10 (2022)', 'ThinkPad X1 Carbon Gen 11 (2023)', 'ThinkPad X1 Carbon Gen 12 (2024)', 'ThinkPad X1 Yoga Gen 5 (2020)', 'ThinkPad X1 Yoga Gen 6 (2021)', 'ThinkPad X1 Yoga Gen 7 (2022)', 'ThinkPad X1 Yoga Gen 8 (2023)', 'ThinkPad X1 2-in-1 Gen 9 (2024)', 'ThinkPad X13 Gen 1 (2020)', 'ThinkPad X13 Gen 2 (2021)', 'ThinkPad X13 Gen 3 (2022)', 'ThinkPad X13 Gen 4 (2023)', 'ThinkPad X13 Gen 5 (2024)', 'ThinkPad P14s Gen 1 (2020)', 'ThinkPad P14s Gen 2 (2021)', 'ThinkPad P14s Gen 3 (2022)', 'ThinkPad P14s Gen 4 (2023)', 'ThinkPad P14s Gen 5 (2024)', 'ThinkPad P1 Gen 3 (2020)', 'ThinkPad P1 Gen 4 (2021)', 'ThinkPad P1 Gen 5 (2022)', 'ThinkPad P1 Gen 6 (2023)', 'ThinkPad P1 Gen 7 (2024)', 'ThinkPad E14 Gen 2 (2020)', 'ThinkPad E14 Gen 3 (2021)', 'ThinkPad E14 Gen 4 (2022)', 'ThinkPad E14 Gen 5 (2023)', 'ThinkPad E14 Gen 6 (2024)', 'ThinkPad E15 Gen 2 (2020)', 'ThinkPad E15 Gen 3 (2021)', 'ThinkPad E15 Gen 4 (2022)', 'ThinkPad E16 Gen 1 (2023)', 'ThinkPad E16 Gen 2 (2024)', 'IdeaPad 3 14 (2020)', 'IdeaPad 3 15 (2021)', 'IdeaPad 5 14 (2020)', 'IdeaPad 5 15 (2021)', 'IdeaPad Slim 5 14 (2023)', 'IdeaPad Slim 5 16 (2024)', 'IdeaPad Flex 5 14 (2021)', 'Yoga Slim 7 14 (2020)', 'Yoga Slim 7 Pro 14 (2021)', 'Yoga Slim 7 Pro X (2022)', 'Yoga 7 14 (2022)', 'Yoga 9 14 (2023)', 'Legion 5 15 (2020)', 'Legion 5 15 (2021)', 'Legion 5 16 (2022)', 'Legion 5 Pro 16 (2021)', 'Legion 5 Pro 16 (2022)', 'Legion 7 16 (2021)', 'Legion Pro 5 16 (2023)', 'Legion Pro 7 16 (2023)', 'LOQ 15IRH8 (2023)', 'LOQ 15AHP9 (2024)', 'ThinkBook 14 G2 (2020)', 'ThinkBook 14 G4 (2022)', 'ThinkBook 14 G6 (2023)', 'ThinkBook 14 G7 (2024)', 'ThinkBook 16 G4 (2022)', 'ThinkBook 16 G6 (2023)', 'ThinkBook 16 G7 (2024)'],
        'Počítač' => ['ThinkCentre M720', 'ThinkCentre M920', 'ThinkCentre M70q', 'ThinkCentre M80q', 'ThinkCentre M90q', 'IdeaCentre 3', 'IdeaCentre 5', 'IdeaCentre AIO 3', 'IdeaCentre AIO 5', 'Legion T5', 'Legion T7', 'ThinkStation P330', 'ThinkStation P360', 'ThinkStation P520', 'ThinkStation P620'],
    ],
    'Dell' => [
        'Notebook' => ['XPS 13 9300 (2020)', 'XPS 13 9310 (2020/2021)', 'XPS 13 Plus 9320 (2022)', 'XPS 13 9340 (2024)', 'XPS 14 9440 (2024)', 'XPS 15 9500 (2020)', 'XPS 15 9510 (2021)', 'XPS 15 9520 (2022)', 'XPS 15 9530 (2023)', 'XPS 16 9640 (2024)', 'XPS 17 9700 (2020)', 'XPS 17 9710 (2021)', 'XPS 17 9720 (2022)', 'XPS 17 9730 (2023)', 'Inspiron 14 5406 (2020)', 'Inspiron 14 5410 (2021)', 'Inspiron 14 5420 (2022)', 'Inspiron 14 5430 (2023)', 'Inspiron 14 5440 (2024)', 'Inspiron 15 5502 (2020)', 'Inspiron 15 5510 (2021)', 'Inspiron 15 3520 (2022)', 'Inspiron 15 3530 (2023)', 'Inspiron 16 5620 (2022)', 'Inspiron 16 5630 (2023)', 'Latitude 5410 (2020)', 'Latitude 5420 (2021)', 'Latitude 5430 (2022)', 'Latitude 5440 (2023)', 'Latitude 5450 (2024)', 'Latitude 7410 (2020)', 'Latitude 7420 (2021)', 'Latitude 7430 (2022)', 'Latitude 7440 (2023)', 'Latitude 7450 (2024)', 'Precision 3560 (2021)', 'Precision 3570 (2022)', 'Precision 3580 (2023)', 'Precision 3590 (2024)', 'Precision 5550 (2020)', 'Precision 5560 (2021)', 'Precision 5570 (2022)', 'Precision 5680 (2023)', 'Precision 5690 (2024)', 'Dell G15 5510 (2021)', 'Dell G15 5520 (2022)', 'Dell G15 5530 (2023)', 'Alienware m15 R3 (2020)', 'Alienware m15 R4 (2021)', 'Alienware m15 R7 (2022)', 'Alienware m16 R1 (2023)', 'Alienware m16 R2 (2024)', 'Alienware x14 R1 (2022)', 'Alienware x14 R2 (2023)', 'Alienware x16 R1 (2023)', 'Alienware x16 R2 (2024)'],
        'Počítač' => ['OptiPlex 3020', 'OptiPlex 3040', 'OptiPlex 3050', 'OptiPlex 3060', 'OptiPlex 3070', 'OptiPlex 3080', 'OptiPlex 3090', 'OptiPlex 5000', 'OptiPlex 7000', 'Precision T1700', 'Precision 3430', 'Precision 3630', 'Precision 5820', 'Precision 7820', 'XPS Desktop', 'Inspiron Desktop', 'Vostro Desktop', 'Alienware Aurora R10', 'Alienware Aurora R12', 'Alienware Aurora R13', 'Alienware Aurora R15', 'Alienware Aurora R16'],
    ],
    'HP' => [
        'Notebook' => ['EliteBook 840 G7 (2020)', 'EliteBook 840 G8 (2021)', 'EliteBook 840 G9 (2022)', 'EliteBook 840 G10 (2023)', 'EliteBook 840 G11 (2024)', 'EliteBook 845 G7 (2020)', 'EliteBook 845 G8 (2021)', 'EliteBook 845 G9 (2022)', 'EliteBook 845 G10 (2023)', 'EliteBook 845 G11 (2024)', 'EliteBook 860 G9 (2022)', 'EliteBook 860 G10 (2023)', 'EliteBook 860 G11 (2024)', 'Elite Dragonfly G2 (2021)', 'Elite Dragonfly G3 (2022)', 'Dragonfly G4 (2023)', 'ProBook 430 G7 (2020)', 'ProBook 430 G8 (2021)', 'ProBook 430 G9 (2022)', 'ProBook 430 G10 (2023)', 'ProBook 430 G11 (2024)', 'ProBook 440 G7 (2020)', 'ProBook 440 G8 (2021)', 'ProBook 440 G9 (2022)', 'ProBook 440 G10 (2023)', 'ProBook 440 G11 (2024)', 'ProBook 450 G7 (2020)', 'ProBook 450 G8 (2021)', 'ProBook 450 G9 (2022)', 'ProBook 450 G10 (2023)', 'ProBook 450 G11 (2024)', 'ZBook Firefly 14 G7 (2020)', 'ZBook Firefly 14 G8 (2021)', 'ZBook Firefly 14 G9 (2022)', 'ZBook Firefly 14 G10 (2023)', 'ZBook Firefly 14 G11 (2024)', 'ZBook Studio G7 (2020)', 'ZBook Studio G8 (2021)', 'ZBook Studio G9 (2022)', 'ZBook Studio G10 (2023)', 'ZBook Fury 15 G7 (2020)', 'ZBook Fury 15 G8 (2021)', 'ZBook Fury 16 G9 (2022)', 'ZBook Fury 16 G10 (2023)', 'ZBook Fury 16 G11 (2024)', 'Spectre x360 13 (2020)', 'Spectre x360 14 (2021)', 'Spectre x360 14 (2022)', 'Spectre x360 14 (2023)', 'Spectre x360 14 (2024)', 'Spectre x360 16 (2022)', 'Spectre x360 16 (2023)', 'Envy x360 13 (2020)', 'Envy x360 13 (2022)', 'Envy x360 14 (2024)', 'Envy x360 15 (2021)', 'Envy x360 15 (2023)', 'Envy x360 16 (2024)', 'Pavilion 14 (2020)', 'Pavilion 14 (2022)', 'Pavilion 15 (2020)', 'Pavilion 15 (2022)', 'Pavilion Plus 14 (2023)', 'Pavilion x360 14 (2021)', 'OMEN 15 (2020)', 'OMEN 16 (2021)', 'OMEN 16 (2023)', 'OMEN 16 (2024)', 'OMEN 17 (2023)', 'Victus 15 (2022)', 'Victus 15 (2023)', 'Victus 16 (2021)', 'Victus 16 (2023)', 'HP 250 G8 (2021)', 'HP 250 G9 (2022)', 'HP 250 G10 (2023)', 'HP 255 G8 (2021)', 'HP 255 G9 (2022)', 'HP 255 G10 (2023)'],
        'Počítač' => ['Pavilion Desktop', 'Envy Desktop', 'OMEN 25L', 'OMEN 30L', 'OMEN 40L', 'OMEN 45L', 'Victus 15L', 'EliteDesk 800', 'ProDesk 400', 'ProDesk 600', 'Z2 Workstation', 'Z4 Workstation', 'Z6 Workstation', 'Z8 Workstation', 'HP All-in-One 22', 'HP All-in-One 24', 'HP All-in-One 27'],
    ],
    'Acer' => [
        'Notebook' => ['Aspire 3 A315-58 (2021)', 'Aspire 3 A315-59 (2022)', 'Aspire 3 A315-24P (2023)', 'Aspire 5 A515-55 (2020)', 'Aspire 5 A515-56 (2021)', 'Aspire 5 A515-57 (2022)', 'Aspire 5 A515-58M (2023)', 'Aspire 7 A715-42G (2021)', 'Aspire 7 A715-76G (2022)', 'Swift 3 SF314-42 (2020)', 'Swift 3 SF314-511 (2021)', 'Swift 3 SF314-512 (2022)', 'Swift X SFX14-41G (2021)', 'Swift X SFX14-51G (2022)', 'Swift X 14 SFX14-71G (2023)', 'Swift Go 14 SFG14-71 (2023)', 'Swift Go 14 SFG14-72 (2024)', 'Swift Go 16 SFG16-71 (2023)', 'Swift Go 16 SFG16-72 (2024)', 'Spin 3 SP314-54N (2020)', 'Spin 3 SP314-55N (2021)', 'Spin 5 SP513-54N (2020)', 'Spin 5 SP514-51N (2022)', 'TravelMate P2 TMP214 (2020)', 'TravelMate P2 TMP215 (2021)', 'TravelMate P4 TMP414 (2022)', 'TravelMate P6 TMP614 (2023)', 'Predator Helios 300 PH315-53 (2020)', 'Predator Helios 300 PH315-54 (2021)', 'Predator Helios 300 PH315-55 (2022)', 'Predator Helios Neo 16 PHN16-71 (2023)', 'Predator Helios Neo 16 PHN16-72 (2024)', 'Predator Triton 500 SE PT516-51s (2021)', 'Nitro 5 AN515-55 (2020)', 'Nitro 5 AN515-57 (2021)', 'Nitro 5 AN515-58 (2022)', 'Nitro 16 AN16-41 (2023)', 'Nitro 16 AN16-42 (2024)', 'Nitro V 15 ANV15-51 (2023)', 'Chromebook Spin 713 (2020)', 'Chromebook Spin 714 (2022)'],
        'Počítač' => ['Aspire TC', 'Aspire XC', 'Veriton X', 'Veriton M', 'Predator Orion 3000', 'Predator Orion 5000', 'Nitro 50', 'ConceptD 300', 'ConceptD 500'],
    ],
    'MSI' => [
        'Notebook' => ['Modern 14 B11M (2021)', 'Modern 14 C12M (2022)', 'Modern 14 C13M (2023)', 'Modern 15 A11M (2021)', 'Modern 15 B12M (2022)', 'Modern 15 B13M (2023)', 'Prestige 14 Evo A11M (2021)', 'Prestige 14 Evo A12M (2022)', 'Prestige 14 Evo B13M (2023)', 'Prestige 13 Evo A13M (2023)', 'Prestige 13 AI Evo A14M (2024)', 'Prestige 16 Evo A13M (2023)', 'Prestige 16 AI Evo B1M (2024)', 'Summit E13 Flip Evo A11MT (2021)', 'Summit E13 Flip Evo A12MT (2022)', 'Summit E13 Flip Evo A13MT (2023)', 'Summit E14 Flip Evo A12MT (2022)', 'Summit E14 Flip Evo A13MT (2023)', 'Katana GF66 11UE (2021)', 'Katana GF66 12UE (2022)', 'Katana 15 B12V (2023)', 'Katana 15 B13V (2023)', 'Katana 17 B13V (2023)', 'Cyborg 15 A12V (2023)', 'Cyborg 15 A13V (2023)', 'Thin GF63 10SC (2020)', 'Thin GF63 11UC (2021)', 'Thin GF63 12VE (2023)', 'Pulse GL66 11UE (2021)', 'Pulse GL66 12UE (2022)', 'Stealth 15M A11UE (2021)', 'Stealth 15M A12UE (2022)', 'Stealth 14 Studio A13V (2023)', 'Stealth 16 Studio A13V (2023)', 'Stealth 16 AI Studio A1V (2024)', 'Vector GP66 11UG (2021)', 'Vector GP66 12UG (2022)', 'Vector GP68 HX 13V (2023)', 'Vector GP68 HX 14V (2024)', 'Raider GE66 10SGS (2020)', 'Raider GE66 11UH (2021)', 'Raider GE66 12U (2022)', 'Raider GE78 HX 13V (2023)', 'Raider GE78 HX 14V (2024)', 'Creator Z16 A11U (2021)', 'Creator Z16 A12U (2022)', 'CreatorPro Z16P B12U (2022)', 'Titan GT77 12U (2022)', 'Titan GT77 HX 13V (2023)', 'Titan 18 HX A14V (2024)'],
        'Počítač' => ['MAG Infinite', 'MAG Codex', 'MEG Trident X', 'Trident 3', 'Aegis RS', 'Creator P50', 'Cubi 5', 'Cubi N', 'Pro DP21', 'Pro DP130'],
    ],
    'Sony' => [
        'Telefon' => ['Xperia Z', 'Xperia Z1', 'Xperia Z2', 'Xperia Z3', 'Xperia Z5', 'Xperia X', 'Xperia X Compact', 'Xperia X Performance', 'Xperia XZ', 'Xperia XZ1', 'Xperia XZ2', 'Xperia XZ3', 'Xperia 1', 'Xperia 1 II', 'Xperia 1 III', 'Xperia 1 IV', 'Xperia 1 V', 'Xperia 1 VI', 'Xperia 5', 'Xperia 5 II', 'Xperia 5 III', 'Xperia 5 IV', 'Xperia 5 V', 'Xperia 10', 'Xperia 10 II', 'Xperia 10 III', 'Xperia 10 IV', 'Xperia 10 V', 'Xperia 10 VI', 'Xperia Pro', 'Xperia Pro-I', 'Xperia Ace'],
        'Herní konzole' => ['PlayStation 3 Slim', 'PlayStation 3 Super Slim', 'PlayStation 4', 'PlayStation 4 Slim', 'PlayStation 4 Pro', 'PlayStation 5', 'PlayStation 5 Digital Edition', 'PlayStation 5 Slim', 'PlayStation 5 Pro', 'PSP', 'PSP Go', 'PlayStation Vita', 'PlayStation Portal'],
        'Sluchátka' => ['WH-1000XM3', 'WH-1000XM4', 'WH-1000XM5', 'WF-1000XM3', 'WF-1000XM4', 'WF-1000XM5', 'WF-C500', 'WF-C700N', 'WH-CH720N', 'WH-XB910N', 'LinkBuds', 'LinkBuds S', 'Pulse 3D', 'Pulse Elite', 'Pulse Explore'],
    ],
    'Nintendo' => [
        'Herní konzole' => ['Nintendo DS Lite', 'Nintendo DSi', 'Nintendo 3DS', 'Nintendo 3DS XL', 'Nintendo 2DS', 'New Nintendo 3DS', 'New Nintendo 3DS XL', 'Nintendo Wii', 'Nintendo Wii U', 'Nintendo Switch', 'Nintendo Switch Lite', 'Nintendo Switch OLED', 'Nintendo Switch 2'],
    ],
    'Microsoft' => [
        'Herní konzole' => ['Xbox 360 S', 'Xbox 360 E', 'Xbox One', 'Xbox One S', 'Xbox One X', 'Xbox Series S', 'Xbox Series X'],
        'Tablet' => ['Surface RT', 'Surface 2', 'Surface 3', 'Surface Pro 3', 'Surface Pro 4', 'Surface Pro 5', 'Surface Pro 6', 'Surface Pro 7', 'Surface Pro 7+', 'Surface Pro 8', 'Surface Pro 9', 'Surface Pro 10', 'Surface Pro 11', 'Surface Go', 'Surface Go 2', 'Surface Go 3', 'Surface Go 4'],
        'Notebook' => ['Surface Laptop 3 13.5″ (2020)', 'Surface Laptop 3 15″ (2020)', 'Surface Laptop 4 13.5″ (2021)', 'Surface Laptop 4 15″ (2021)', 'Surface Laptop 5 13.5″ (2022)', 'Surface Laptop 5 15″ (2022)', 'Surface Laptop 6 13.5″ (2024)', 'Surface Laptop 6 15″ (2024)', 'Surface Laptop 7 13.8″ (2024)', 'Surface Laptop 7 15″ (2024)', 'Surface Laptop Go (2020)', 'Surface Laptop Go 2 (2022)', 'Surface Laptop Go 3 (2023)', 'Surface Laptop Studio (2021)', 'Surface Laptop Studio 2 (2023)', 'Surface Book 3 13.5″ (2020)', 'Surface Book 3 15″ (2020)'],
    ],
];

function afxProductManufacturers(): array {
    return ['Apple', 'Samsung', 'Xiaomi', 'Asus', 'Doogee', 'Honor', 'Huawei', 'Motorola', 'Nokia',
        'Lenovo', 'Dell', 'HP', 'Acer', 'MSI', 'Sony', 'Nintendo', 'Microsoft'];
}

function afxBrandProductTypes(string $manufacturer, string $k, array $typeIds, array $colors = AFX_ANDROID_COLORS): array {
    $out = [];
    foreach ($typeIds as $id) {
        // hodinky a sluchátka se úložištěm neprodávají (stejně jako Apple Watch/AirPods)
        $out[] = ['id' => $id, 'manuf' => $manufacturer, 'k' => $k,
            'cap' => !in_array($id, ['Hodinky', 'Sluchátka'], true),
            'ram' => false, 'gen' => false,
            'colors' => in_array($id, ['Notebook', 'Počítač'], true) ? AFX_COMPUTER_COLORS : $colors,
            'models' => AFX_BRAND_MODELS[$manufacturer][$id] ?? []];
    }
    return $out;
}

function afxProductAccessoryTypes(): array {
    static $types = null;
    if ($types === null) {
        $ids = [
            'Adaptér',
            'Nabíječka',
            'Kabel USB-C',
            'Kabel Lightning',
            'Kabel Micro USB',
            'Kabel USB-A',
            'Kabel HDMI',
            'Redukce / hub',
            'Obal / kryt',
            'Ochranné sklo',
            'Fólie',
            'Klávesnice',
            'Myš',
            'Sluchátka',
            'Reproduktor',
            'Powerbanka',
            'MagSafe příslušenství',
            'Držák / stojan',
            'Dock / stanice',
            'Řemínek',
            'Stylus / Apple Pencil',
            'AirTag / lokátor',
            'Externí disk / box',
            'Čtečka karet',
        ];
        $types = array_map(static fn($id): array => [
            'id' => $id,
            'manuf' => '',
            'k' => '',
            'cap' => false,
            'ram' => false,
            'gen' => false,
            'colors' => AFX_ACCESSORY_COLORS,
            'models' => [],
            'accessory' => true,
        ], $ids);
    }
    return $types;
}

/* ── PC KOMPONENTY (v4.7.0) ────────────────────────────────────────────────
   Třetí režim naskladnění vedle Zařízení a Příslušenství: paměti, disky, grafické
   karty, procesory, desky, zdroje… Každý typ má VLASTNÍ sadu kolonek ('fields'),
   formulář vykreslí jen ty (klávesnice tak nikdy neuvidí RAM a paměť nikdy baterii).
   Definice pole: key (klíč v POSTu comp[key]), label (= název [PARAMETER "…"] i řádek
   popisu), options (nabídka; prázdné = volný text), custom (smí „✏️ Vlastní…"),
   title (jde do názvu), titleFmt ('%s' = hodnota), titleSkip (hodnoty, které do
   názvu nepatří), before (v názvu PŘED modelem), suffix (jednotka volného textu),
   width (šířka sloupce 2–6). 'prefix' začíná název („Operační paměť Kingston…"),
   'group' je skupina na e-shopu (Ostatní zařízení › Komponenty › …).
   Názvy typů a prefixů jsou volené tak, aby je e-shop poznal i sám z názvu. */
const AFX_COMPONENT_MANUFACTURERS = ['ADATA', 'AMD', 'Apple', 'Arctic', 'ASRock', 'ASUS', 'be quiet!', 'Cooler Master',
    'Corsair', 'Crucial', 'DeepCool', 'Dell', 'EVGA', 'Fractal Design', 'G.Skill', 'Gainward', 'Gigabyte', 'Goodram',
    'HP', 'Intel', 'Kingston', 'Kioxia', 'Lenovo', 'Lexar', 'Lian Li', 'Micron', 'MSI', 'Noctua', 'NVIDIA', 'NZXT',
    'Palit', 'Patriot', 'PNY', 'PowerColor', 'Samsung', 'SanDisk', 'Sapphire', 'Seagate', 'Seasonic', 'SK Hynix',
    'Thermaltake', 'Toshiba', 'TP-Link', 'Transcend', 'Verbatim', 'WD', 'XFX', 'Zotac'];
const AFX_COMPONENT_SOCKETS = ['LGA 775', 'LGA 1150', 'LGA 1151', 'LGA 1155', 'LGA 1156', 'LGA 1200', 'LGA 1366',
    'LGA 1700', 'LGA 1851', 'LGA 2011', 'LGA 2011-3', 'LGA 2066', 'AM2+', 'AM3', 'AM3+', 'AM4', 'AM5', 'FM2+', 'TR4', 'sTRX4'];
const AFX_COMPONENT_GPU_CHIPS = [
    'GeForce GT 710', 'GeForce GT 730', 'GeForce GT 1030',
    'GeForce GTX 750 Ti', 'GeForce GTX 960', 'GeForce GTX 970', 'GeForce GTX 980', 'GeForce GTX 980 Ti',
    'GeForce GTX 1050', 'GeForce GTX 1050 Ti', 'GeForce GTX 1060', 'GeForce GTX 1070', 'GeForce GTX 1070 Ti', 'GeForce GTX 1080', 'GeForce GTX 1080 Ti',
    'GeForce GTX 1650', 'GeForce GTX 1650 Super', 'GeForce GTX 1660', 'GeForce GTX 1660 Super', 'GeForce GTX 1660 Ti',
    'GeForce RTX 2060', 'GeForce RTX 2060 Super', 'GeForce RTX 2070', 'GeForce RTX 2070 Super', 'GeForce RTX 2080', 'GeForce RTX 2080 Super', 'GeForce RTX 2080 Ti',
    'GeForce RTX 3050', 'GeForce RTX 3060', 'GeForce RTX 3060 Ti', 'GeForce RTX 3070', 'GeForce RTX 3070 Ti', 'GeForce RTX 3080', 'GeForce RTX 3080 Ti', 'GeForce RTX 3090', 'GeForce RTX 3090 Ti',
    'GeForce RTX 4060', 'GeForce RTX 4060 Ti', 'GeForce RTX 4070', 'GeForce RTX 4070 Super', 'GeForce RTX 4070 Ti', 'GeForce RTX 4070 Ti Super', 'GeForce RTX 4080', 'GeForce RTX 4080 Super', 'GeForce RTX 4090',
    'GeForce RTX 5060', 'GeForce RTX 5060 Ti', 'GeForce RTX 5070', 'GeForce RTX 5070 Ti', 'GeForce RTX 5080', 'GeForce RTX 5090',
    'Radeon RX 460', 'Radeon RX 470', 'Radeon RX 480', 'Radeon RX 550', 'Radeon RX 560', 'Radeon RX 570', 'Radeon RX 580', 'Radeon RX 590',
    'Radeon RX 5500 XT', 'Radeon RX 5600 XT', 'Radeon RX 5700', 'Radeon RX 5700 XT',
    'Radeon RX 6500 XT', 'Radeon RX 6600', 'Radeon RX 6600 XT', 'Radeon RX 6650 XT', 'Radeon RX 6700 XT', 'Radeon RX 6750 XT', 'Radeon RX 6800', 'Radeon RX 6800 XT', 'Radeon RX 6900 XT', 'Radeon RX 6950 XT',
    'Radeon RX 7600', 'Radeon RX 7600 XT', 'Radeon RX 7700 XT', 'Radeon RX 7800 XT', 'Radeon RX 7900 GRE', 'Radeon RX 7900 XT', 'Radeon RX 7900 XTX',
    'Radeon RX 9060 XT', 'Radeon RX 9070', 'Radeon RX 9070 XT',
    'Arc A380', 'Arc A580', 'Arc A750', 'Arc A770', 'Arc B570', 'Arc B580',
    'Quadro P620', 'Quadro P1000', 'Quadro P2000', 'Quadro RTX 4000', 'RTX A2000', 'RTX A4000',
];

/** Pole pro VLASTNÍ (neznámý) typ komponenty — jedna volná kolonka do názvu. */
function afxProductComponentGenericFields(): array {
    return [
        ['key' => 'spec', 'label' => 'Specifikace', 'options' => [], 'title' => true, 'width' => 6,
            'placeholder' => 'např. rozhraní, velikost, kapacita…'],
    ];
}

function afxProductComponentTypes(): array {
    static $types = null;
    if ($types !== null) return $types;
    $yesNo = ['Ano', 'Ne'];
    $health = ['key' => 'health', 'label' => 'Zdraví disku (SMART)', 'options' => [], 'suffix' => '%', 'width' => 3, 'placeholder' => 'např. 98'];
    $defs = [
        ['id' => 'Operační paměť (RAM)', 'prefix' => 'Operační paměť', 'group' => 'Operační paměti', 'icon' => 'fa-memory', 'fields' => [
            ['key' => 'capacity', 'label' => 'Kapacita', 'title' => true, 'custom' => true,
                'options' => ['1 GB', '2 GB', '4 GB', '8 GB', '16 GB', '32 GB', '48 GB', '64 GB', '96 GB', '128 GB']],
            ['key' => 'modules', 'label' => 'Počet modulů', 'title' => true, 'titleFmt' => '(kit %s)', 'titleSkip' => ['1 ks'],
                'options' => ['1 ks', '2 ks', '4 ks', '8 ks']],
            ['key' => 'mem_type', 'label' => 'Typ paměti', 'title' => true, 'custom' => true,
                'options' => ['DDR', 'DDR2', 'DDR3', 'DDR3L', 'DDR4', 'DDR5']],
            ['key' => 'mem_form', 'label' => 'Provedení', 'title' => true,
                'options' => ['DIMM', 'SO-DIMM', 'ECC DIMM', 'ECC SO-DIMM']],
            ['key' => 'mem_speed', 'label' => 'Frekvence', 'title' => true, 'custom' => true,
                'options' => ['800 MHz', '1066 MHz', '1333 MHz', '1600 MHz', '1866 MHz', '2133 MHz', '2400 MHz', '2666 MHz', '2933 MHz',
                    '3000 MHz', '3200 MHz', '3600 MHz', '4000 MHz', '4800 MHz', '5200 MHz', '5600 MHz', '6000 MHz', '6400 MHz', '7200 MHz']],
            ['key' => 'mem_cl', 'label' => 'Časování', 'custom' => true,
                'options' => ['CL9', 'CL10', 'CL11', 'CL14', 'CL15', 'CL16', 'CL17', 'CL18', 'CL19', 'CL20', 'CL22', 'CL30', 'CL32', 'CL36', 'CL38', 'CL40']],
        ]],
        ['id' => 'Pevný disk SSD', 'prefix' => 'Pevný disk SSD', 'group' => 'Disky a úložiště', 'icon' => 'fa-hard-drive', 'fields' => [
            ['key' => 'capacity', 'label' => 'Kapacita', 'title' => true, 'custom' => true,
                'options' => ['120 GB', '128 GB', '240 GB', '250 GB', '256 GB', '480 GB', '500 GB', '512 GB', '960 GB', '1 TB', '2 TB', '4 TB', '8 TB']],
            ['key' => 'disk_form', 'label' => 'Formát', 'title' => true, 'custom' => true,
                'options' => ['2,5″', 'M.2 2230', 'M.2 2242', 'M.2 2260', 'M.2 2280', 'M.2 22110', 'mSATA', 'U.2', 'Apple (proprietární)']],
            ['key' => 'disk_iface', 'label' => 'Rozhraní', 'title' => true, 'custom' => true,
                'options' => ['SATA III', 'NVMe PCIe 3.0', 'NVMe PCIe 4.0', 'NVMe PCIe 5.0', 'USB (externí)']],
            $health,
            ['key' => 'tbw', 'label' => 'Zapsáno (TBW)', 'options' => [], 'suffix' => 'TB', 'width' => 3, 'placeholder' => 'např. 12'],
        ]],
        ['id' => 'Pevný disk HDD', 'prefix' => 'Pevný disk HDD', 'group' => 'Disky a úložiště', 'icon' => 'fa-hard-drive', 'fields' => [
            ['key' => 'capacity', 'label' => 'Kapacita', 'title' => true, 'custom' => true,
                'options' => ['160 GB', '250 GB', '320 GB', '500 GB', '750 GB', '1 TB', '2 TB', '3 TB', '4 TB', '6 TB', '8 TB', '10 TB', '12 TB', '14 TB', '16 TB', '18 TB', '20 TB']],
            ['key' => 'disk_form', 'label' => 'Formát', 'title' => true, 'options' => ['2,5″', '3,5″']],
            ['key' => 'disk_iface', 'label' => 'Rozhraní', 'title' => true, 'custom' => true,
                'options' => ['SATA III', 'SATA II', 'SAS', 'IDE (PATA)', 'USB (externí)']],
            ['key' => 'rpm', 'label' => 'Otáčky', 'title' => true,
                'options' => ['5400 ot./min', '5900 ot./min', '7200 ot./min', '10000 ot./min', '15000 ot./min']],
            ['key' => 'cache', 'label' => 'Vyrovnávací paměť', 'options' => ['8 MB', '16 MB', '32 MB', '64 MB', '128 MB', '256 MB', '512 MB']],
            $health,
            ['key' => 'hours', 'label' => 'Naběháno hodin', 'options' => [], 'suffix' => 'h', 'width' => 3, 'placeholder' => 'např. 5400'],
        ]],
        ['id' => 'Grafická karta', 'prefix' => 'Grafická karta', 'group' => 'Grafické karty', 'icon' => 'fa-display', 'fields' => [
            ['key' => 'gpu_chip', 'label' => 'Grafický čip', 'title' => true, 'before' => true, 'custom' => true, 'width' => 4,
                'options' => AFX_COMPONENT_GPU_CHIPS],
            ['key' => 'vram', 'label' => 'Paměť (VRAM)', 'title' => true, 'custom' => true,
                'options' => ['1 GB', '2 GB', '3 GB', '4 GB', '6 GB', '8 GB', '10 GB', '11 GB', '12 GB', '16 GB', '20 GB', '24 GB', '32 GB']],
            ['key' => 'vram_type', 'label' => 'Typ paměti', 'options' => ['GDDR3', 'GDDR5', 'GDDR5X', 'GDDR6', 'GDDR6X', 'GDDR7']],
            ['key' => 'gpu_power', 'label' => 'Přídavné napájení', 'custom' => true,
                'options' => ['bez přídavného', '6-pin', '8-pin', '6+8-pin', '2× 8-pin', '3× 8-pin', '12VHPWR (16-pin)']],
            ['key' => 'gpu_out', 'label' => 'Výstupy', 'options' => [], 'width' => 5, 'placeholder' => 'např. HDMI, 3× DisplayPort'],
        ]],
        ['id' => 'Procesor', 'prefix' => 'Procesor', 'group' => 'Procesory', 'icon' => 'fa-microchip', 'fields' => [
            ['key' => 'socket', 'label' => 'Patice', 'title' => true, 'custom' => true, 'options' => AFX_COMPONENT_SOCKETS],
            ['key' => 'cores', 'label' => 'Počet jader', 'options' => ['2', '4', '6', '8', '10', '12', '14', '16', '20', '24', '32', '64'], 'custom' => true],
            ['key' => 'threads', 'label' => 'Počet vláken', 'options' => ['2', '4', '8', '12', '16', '20', '24', '28', '32', '48', '64', '128'], 'custom' => true],
            ['key' => 'freq', 'label' => 'Frekvence', 'options' => [], 'suffix' => 'GHz', 'width' => 3, 'placeholder' => 'např. 3,6'],
            ['key' => 'igpu', 'label' => 'Integrovaná grafika', 'options' => $yesNo],
            ['key' => 'cpu_pack', 'label' => 'Balení', 'options' => ['Box s chladičem', 'Box bez chladiče', 'Tray (bez krabice)']],
        ]],
        ['id' => 'Základní deska', 'prefix' => 'Základní deska', 'group' => 'Základní desky', 'icon' => 'fa-server', 'fields' => [
            ['key' => 'socket', 'label' => 'Patice', 'title' => true, 'custom' => true, 'options' => AFX_COMPONENT_SOCKETS],
            ['key' => 'chipset', 'label' => 'Čipset', 'title' => true, 'options' => [], 'width' => 3, 'placeholder' => 'např. B550, Z690'],
            ['key' => 'mb_form', 'label' => 'Formát', 'title' => true, 'options' => ['ATX', 'Micro-ATX', 'Mini-ITX', 'E-ATX']],
            ['key' => 'mem_type', 'label' => 'Typ pamětí', 'title' => true, 'options' => ['DDR2', 'DDR3', 'DDR4', 'DDR5']],
            ['key' => 'mem_slots', 'label' => 'Počet slotů RAM', 'options' => ['2', '4', '8']],
            ['key' => 'wifi', 'label' => 'Wi-Fi', 'options' => $yesNo],
        ]],
        ['id' => 'Napájecí zdroj', 'prefix' => 'Napájecí zdroj', 'group' => 'Zdroje', 'icon' => 'fa-plug-circle-bolt', 'fields' => [
            ['key' => 'power', 'label' => 'Výkon', 'title' => true, 'custom' => true,
                'options' => ['300 W', '350 W', '400 W', '450 W', '500 W', '550 W', '600 W', '650 W', '700 W', '750 W', '850 W', '1000 W', '1200 W', '1600 W']],
            ['key' => 'psu_cert', 'label' => 'Certifikace', 'title' => true, 'titleSkip' => ['bez certifikace'],
                'options' => ['bez certifikace', '80 PLUS', '80 PLUS Bronze', '80 PLUS Silver', '80 PLUS Gold', '80 PLUS Platinum', '80 PLUS Titanium']],
            ['key' => 'psu_form', 'label' => 'Formát', 'title' => true, 'titleSkip' => ['ATX'], 'options' => ['ATX', 'SFX', 'SFX-L', 'TFX', 'Flex ATX']],
            ['key' => 'psu_mod', 'label' => 'Modularita', 'options' => ['nemodulární', 'semi-modulární', 'plně modulární']],
        ]],
        ['id' => 'Chladič / chlazení', 'prefix' => 'Chladič', 'group' => 'Chlazení', 'icon' => 'fa-fan', 'fields' => [
            ['key' => 'cool_kind', 'label' => 'Druh', 'title' => true, 'custom' => true,
                'options' => ['vzduchový na procesor', 'vodní AIO', 'ventilátor do skříně', 'pasivní (M.2 / čipset)', 'pro notebook']],
            ['key' => 'cool_size', 'label' => 'Velikost', 'title' => true, 'custom' => true,
                'options' => ['80 mm', '92 mm', '120 mm', '140 mm', '240 mm', '280 mm', '360 mm', '420 mm']],
            ['key' => 'cool_sockets', 'label' => 'Kompatibilní patice', 'options' => [], 'width' => 6, 'placeholder' => 'např. AM4, AM5, LGA 1700'],
        ]],
        ['id' => 'Počítačová skříň', 'prefix' => 'Počítačová skříň', 'group' => 'Počítačové skříně', 'icon' => 'fa-computer', 'color' => true, 'fields' => [
            ['key' => 'case_form', 'label' => 'Typ skříně', 'title' => true,
                'options' => ['Mini Tower', 'Midi Tower', 'Big Tower', 'Mini-ITX / SFF', 'Desktop (ležatá)', 'Rack']],
            ['key' => 'case_mb', 'label' => 'Největší deska', 'options' => ['Mini-ITX', 'Micro-ATX', 'ATX', 'E-ATX']],
            ['key' => 'case_side', 'label' => 'Bočnice', 'options' => ['tvrzené sklo', 'plexi', 'plná']],
        ]],
        ['id' => 'Rozšiřující karta', 'prefix' => 'Rozšiřující karta', 'group' => 'Rozšiřující karty', 'icon' => 'fa-ethernet', 'fields' => [
            ['key' => 'card_kind', 'label' => 'Druh karty', 'title' => true, 'custom' => true, 'width' => 4,
                'options' => ['síťová (LAN)', 'Wi-Fi / Bluetooth', 'zvuková', 'USB řadič', 'SATA / RAID řadič', 'Thunderbolt', 'střihová / capture', 'M.2 adaptér']],
            ['key' => 'card_iface', 'label' => 'Rozhraní', 'title' => true, 'custom' => true,
                'options' => ['PCIe x1', 'PCIe x4', 'PCIe x16', 'M.2', 'Mini PCIe', 'PCI', 'USB']],
        ]],
        ['id' => 'Optická mechanika (DVD / Blu-ray)', 'prefix' => 'Optická mechanika', 'group' => 'Externí boxy a mechaniky', 'icon' => 'fa-compact-disc', 'fields' => [
            ['key' => 'odd_kind', 'label' => 'Druh', 'title' => true,
                'options' => ['DVD-ROM', 'DVD vypalovačka', 'Blu-ray', 'Blu-ray vypalovačka']],
            ['key' => 'odd_form', 'label' => 'Provedení', 'title' => true,
                'options' => ['interní 5,25″', 'interní slim (notebook)', 'externí USB']],
            ['key' => 'odd_iface', 'label' => 'Rozhraní', 'options' => ['SATA', 'IDE (PATA)', 'USB']],
        ]],
    ];
    $types = array_map(static function (array $d): array {
        return $d + ['manuf' => '', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false,
            'colors' => AFX_COMPUTER_COLORS, 'models' => [], 'component' => true, 'color' => false];
    }, $defs);
    return $types;
}

/** Def typu komponenty; neznámý (vlastní) typ dostane obecnou kolonku „Specifikace". */
function afxProductComponentTypeById(string $id): array {
    $id = trim($id);
    foreach (afxProductComponentTypes() as $t) {
        if (mb_strtolower($t['id']) === mb_strtolower($id)) return $t;
    }
    // vlastní typ zapsaný dřív jinou velikostí písmen („kabel napájecí" × „Kabel napájecí")
    // → použít uloženou podobu, ať se název shoduje s náhledem ve formuláři
    if ($id !== '' && function_exists('afxCatalogCustomAll')) {
        foreach ((afxCatalogCustomAll()['component_type'][''] ?? []) as $known) {
            if (mb_strtolower((string)$known) === mb_strtolower($id)) { $id = (string)$known; break; }
        }
    }
    return ['id' => $id, 'prefix' => $id, 'group' => 'Další komponenty', 'icon' => 'fa-puzzle-piece',
        'manuf' => '', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false,
        'colors' => AFX_COMPUTER_COLORS, 'models' => [], 'component' => true, 'color' => true, 'custom' => true,
        'fields' => afxProductComponentGenericFields()];
}

/** Očistí hodnoty kolonek komponenty podle defu typu: jen známé klíče, ořez délky,
 *  jednotka u volného textu („98" → „98 %"). Vrací [key => hodnota] jen neprázdné. */
function afxProductComponentValues(array $def, $raw): array {
    $out = [];
    if (!is_array($raw)) return $out;
    foreach ($def['fields'] ?? [] as $f) {
        $key = (string)$f['key'];
        $v = isset($raw[$key]) && is_scalar($raw[$key]) ? trim((string)$raw[$key]) : '';
        $v = trim(preg_replace('/\s+/u', ' ', str_replace(['|', "\r", "\n"], ' ', $v)) ?? '');
        if ($v === '' || str_contains($v, 'Vlastní…')) continue;
        $v = mb_substr($v, 0, 80);
        $suffix = (string)($f['suffix'] ?? '');
        if ($suffix !== '') {
            // jednotka vždy stejně: „5400h" i „5400 h" → „5400 h"
            $v = trim(preg_replace('/\s*' . preg_quote($suffix, '/') . '$/iu', '', $v) ?? $v);
            if ($v === '') continue;
            $v = $v . ' ' . $suffix;
        }
        $out[$key] = $v;
    }
    return $out;
}

/** Části názvu komponenty: ['before' => […], 'after' => […]] podle 'title' polí. */
function afxProductComponentTitleParts(array $def, array $values, bool $withCapacity = true): array {
    $before = []; $after = [];
    foreach ($def['fields'] ?? [] as $f) {
        if (empty($f['title'])) continue;
        $key = (string)$f['key'];
        $v = (string)($values[$key] ?? '');
        if ($v === '' || in_array($v, $f['titleSkip'] ?? [], true)) continue;
        if (!$withCapacity && $key === 'capacity') continue;
        $part = isset($f['titleFmt']) ? sprintf((string)$f['titleFmt'], $v) : $v;
        if (!empty($f['before'])) $before[] = $part; else $after[] = $part;
    }
    return ['before' => $before, 'after' => $after];
}

/** Složení řádku KOMPONENTY — stejný tvar výstupu jako afxProductAssemble().
 *  Název: „{prefix} {výrobce} {čip} {model} {parametry} {barva}", např.
 *  „Operační paměť Kingston Fury Beast 16 GB DDR4 SO-DIMM 3200 MHz". */
function afxProductAssembleComponent(array $in): array {
    $def = afxProductComponentTypeById(trim((string)($in['typ'] ?? '')));
    $manuf = trim((string)($in['manufacturer'] ?? ''));
    // „|" odděluje položky popisu — v modelu by ho rozbilo
    $model = trim(preg_replace('/\s+/u', ' ', str_replace('|', ' ', (string)($in['model'] ?? ''))) ?? '');
    $values = afxProductComponentValues($def, $in['component'] ?? []);
    $color = !empty($def['color']) ? trim((string)($in['color'] ?? '')) : '';
    $sold = !empty($in['sold']);
    $priceStr = trim((string)($in['price'] ?? ''));
    $gradeRaw = trim((string)($in['grade'] ?? ''));
    $gradeToken = $gradeRaw !== '' ? trim(explode(' ', $gradeRaw)[0]) : 'A';

    $lc = static fn(string $s): string => mb_strtolower($s);
    // model bez zopakovaného výrobce/prefixu („Kingston Fury" při výrobci Kingston)
    $modelClean = $model;
    if ($manuf !== '' && $lc($modelClean) === $lc($manuf)) {
        $modelClean = '';
    } elseif ($manuf !== '' && str_starts_with($lc($modelClean), $lc($manuf) . ' ')) {
        $modelClean = trim(mb_substr($modelClean, mb_strlen($manuf)));
    }
    $prefix = trim((string)($def['prefix'] ?? $def['id']));
    $parts = afxProductComponentTitleParts($def, $values, true);
    $core = array_merge($manuf !== '' ? [$manuf] : [], $parts['before'], $modelClean !== '' ? [$modelClean] : [], $parts['after']);
    $coreText = trim(implode(' ', $core));
    $titleParts = [];
    if ($prefix !== '' && !str_contains($lc($coreText), $lc($prefix))) $titleParts[] = $prefix;
    if ($coreText !== '') $titleParts[] = $coreText;
    if ($color !== '') $titleParts[] = $color;
    $title = trim(implode(' ', $titleParts));

    // products.model (cenovka, hledání, řádek v tabulce): bez výrobce a bez kapacity —
    // výrobce i kapacitu mají vlastní sloupec a cenovka by je tiskla dvakrát.
    $partsNoCap = afxProductComponentTitleParts($def, $values, false);
    $displayModel = trim(implode(' ', array_merge($partsNoCap['before'], $modelClean !== '' ? [$modelClean] : [], $partsNoCap['after'])));
    if ($displayModel === '') $displayModel = $prefix;

    $sd = [];
    if ($gradeToken !== '') $sd[] = 'Stav: ' . $gradeToken;
    $sd[] = 'Typ: ' . $def['id'];
    if ($manuf !== '') $sd[] = 'Výrobce: ' . $manuf;
    if ($modelClean !== '') $sd[] = 'Model: ' . $modelClean;
    $params = [];
    foreach ($def['fields'] ?? [] as $f) {
        $v = (string)($values[(string)$f['key']] ?? '');
        if ($v === '') continue;
        $sd[] = $f['label'] . ': ' . $v;
        $params[] = ['key' => (string)$f['key'], 'label' => (string)$f['label'], 'value' => $v];
    }
    if ($color !== '') $sd[] = 'Barva: ' . $color;
    $sd[] = 'Neplátce DPH — cena je konečná';
    $shortDesc = implode(' | ', $sd);

    $stockVal = $sold ? '0' : '1';
    $stockKey = (string)($in['stock_key'] ?? '');
    $code = (string)($in['code'] ?? '');
    $added = (string)($in['added'] ?? date('Y-m-d H:i'));
    $cap = (string)($values['capacity'] ?? '');

    $assoc = [
        '[PRODUCT_CODE]' => $code,
        '[ACTIVE_YN]' => '1',
        '[TITLE]' => $title,
        '[MANUFACTURER]' => $manuf,
        '[CATEGORIES]' => '',
        '[AVAILABILITY]' => $sold ? 'Vyprodáno' : 'Skladem',
        '[STOCK]' => $stockVal,
        '[PRICE_ORIGINAL "Výchozí"]' => $priceStr,
        '[IS_PRICES_WITH_VAT_YN]' => '1',
        '[VAT]' => '0',
        '[SHORT_DESCRIPTION]' => $shortDesc,
        '[PARAMETER "Výrobce"]' => $manuf,
        '[PARAMETER "Typ zařízení"]' => (string)$def['id'],
        '[PARAMETER "Model"]' => $displayModel,
        '[PARAMETER "Kapacita"]' => $cap,
        '[PARAMETER "Barva"]' => $color,
        '[PARAMETER "Stav"]' => $gradeToken,
        '[STOCK_STOCK "karlin"]' => $stockKey === 'karlin' ? $stockVal : '',
        '[STOCK_STOCK "vaclavak"]' => $stockKey === 'vaclavak' ? $stockVal : '',
        'PRIDANO' => $added,
        'PRODUKT_TYP' => (string)$def['id'],
        'PCR_DATUM' => '',
        'PCR_VYSLEDEK' => '',
        '[IMAGES]' => (string)($in['image_url'] ?? ''),
        // režim + surová data pro editaci (formulář z nich kolonky zase naplní)
        'KATALOG_REZIM' => 'component',
        'KOMPONENTA_SKUPINA' => (string)($def['group'] ?? 'Další komponenty'),
        'KOMPONENTA_MODEL' => $modelClean,
        'KOMPONENTA_POLE' => json_encode($values, JSON_UNESCAPED_UNICODE),
    ];
    foreach ($params as $p) {
        if ($p['key'] === 'capacity') continue;   // už je v „Kapacita"
        $assoc['[PARAMETER "' . $p['label'] . '"]'] = $p['value'];
    }

    return [
        'title' => $title,
        'short_desc' => $shortDesc,
        'assoc' => $assoc,
        'manuf' => $manuf,
        'k' => '',
        'grade_token' => $gradeToken,
        'display_model' => $displayModel,
        'battery_csv' => '',
        'component_values' => $values,
        'component_def' => $def,
    ];
}

/** Typy zařízení: id → [výrobce, K-kód kategorie, cap?, ram?, gen?, barvy, modely]
 *  POZOR: 'ram' už NEznamená „má RAM pole" (RAM/jádra bere každý typ) — znamená
 *  „macový formát názvu" (32 GB/512 GB SSD). Ne-Macy skládají „8 GB RAM 256 GB". */
function afxProductTypes(): array {
    static $types = null;
    if ($types === null) {
        $types = array_merge([
            ['id' => 'iPhone', 'manuf' => 'Apple', 'k' => 'K00039', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_APPLE_COLORS, 'models' => AFX_IPHONES],
            ['id' => 'iPad', 'manuf' => 'Apple', 'k' => 'K00041', 'cap' => true, 'ram' => false, 'gen' => true, 'colors' => AFX_APPLE_COLORS, 'models' => AFX_IPADS],
            ['id' => 'MacBook', 'manuf' => 'Apple', 'k' => '', 'kmatch' => ['K00143', 'K00144'], 'cap' => true, 'ram' => true, 'gen' => false,
                'colors' => ['Space Gray', 'Silver', 'Space Black', 'Starlight', 'Midnight', 'Sky Blue', 'Gold', 'Rose Gold', 'Blush', 'Citrus', 'Indigo'], 'models' => array_merge(AFX_MACBOOKS_PRO, AFX_MACBOOKS_AIR, AFX_MACBOOKS_NEO)],
            ['id' => 'iMac', 'manuf' => 'Apple', 'k' => '', 'cap' => true, 'ram' => true, 'gen' => false, 'colors' => ['Silver', 'Blue', 'Green', 'Pink', 'Purple', 'Yellow', 'Orange'], 'models' => AFX_IMACS],
            ['id' => 'Mac mini', 'manuf' => 'Apple', 'k' => '', 'cap' => true, 'ram' => true, 'gen' => false, 'colors' => ['Silver', 'Space Gray'], 'models' => AFX_MAC_MINI],
            ['id' => 'Mac Studio', 'manuf' => 'Apple', 'k' => '', 'cap' => true, 'ram' => true, 'gen' => false, 'colors' => ['Silver'], 'models' => AFX_MAC_STUDIO],
            ['id' => 'Mac Pro', 'manuf' => 'Apple', 'k' => '', 'cap' => true, 'ram' => true, 'gen' => false, 'colors' => ['Silver', 'Black'], 'models' => AFX_MAC_PRO],
            ['id' => 'Apple Watch', 'manuf' => 'Apple', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false, 'watch' => true, 'colors' => AFX_WATCH_COLORS, 'models' => AFX_APPLE_WATCHES],
            ['id' => 'AirPods', 'manuf' => 'Apple', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false, 'colors' => ['White', 'Midnight', 'Blue', 'Purple', 'Orange'], 'models' => AFX_AIRPODS],
            ['id' => 'Apple TV', 'manuf' => 'Apple', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => ['Black'], 'models' => AFX_APPLE_TV],
            ['id' => 'HomePod', 'manuf' => 'Apple', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false, 'colors' => ['White', 'Midnight', 'Space Gray', 'Yellow', 'Orange', 'Blue'], 'models' => AFX_HOMEPODS],
        ],
        afxBrandProductTypes('Samsung', 'K00135', ['Telefon', 'Tablet', 'Notebook', 'Hodinky', 'Sluchátka']),
        afxBrandProductTypes('Xiaomi', 'K00136', ['Telefon', 'Tablet', 'Hodinky']),
        afxBrandProductTypes('Asus', 'K00137', ['Telefon', 'Tablet', 'Notebook', 'Počítač']),
        afxBrandProductTypes('Doogee', 'K00138', ['Telefon']),
        afxBrandProductTypes('Honor', 'K00139', ['Telefon', 'Tablet', 'Notebook']),
        afxBrandProductTypes('Huawei', 'K00140', ['Telefon', 'Tablet', 'Notebook', 'Hodinky']),
        afxBrandProductTypes('Motorola', 'K00141', ['Telefon', 'Tablet']),
        afxBrandProductTypes('Nokia', 'K00142', ['Telefon', 'Tablet']),
        afxBrandProductTypes('Lenovo', '', ['Telefon', 'Tablet', 'Notebook', 'Počítač']),
        afxBrandProductTypes('Dell', '', ['Notebook', 'Počítač']),
        afxBrandProductTypes('HP', '', ['Notebook', 'Počítač']),
        afxBrandProductTypes('Acer', '', ['Notebook', 'Počítač']),
        afxBrandProductTypes('MSI', '', ['Notebook', 'Počítač']),
        afxBrandProductTypes('Sony', '', ['Telefon', 'Herní konzole', 'Sluchátka']),
        afxBrandProductTypes('Nintendo', '', ['Herní konzole']),
        afxBrandProductTypes('Microsoft', '', ['Herní konzole', 'Tablet', 'Notebook']),
        [
            ['id' => 'Telefon', 'manuf' => '', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_ANDROID_COLORS, 'models' => []],
            ['id' => 'Tablet', 'manuf' => '', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_ANDROID_COLORS, 'models' => []],
            ['id' => 'Notebook', 'manuf' => '', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_COMPUTER_COLORS, 'models' => []],
            ['id' => 'Počítač', 'manuf' => '', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_COMPUTER_COLORS, 'models' => []],
            ['id' => 'Hodinky', 'manuf' => '', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false, 'colors' => AFX_ANDROID_COLORS, 'models' => []],
            // generický def MUSÍ existovat i pro Sluchátka: bez něj by afxProductTypeById
            // u vlastního výrobce vrátil PRVNÍ značkový def (Samsung, cap=false) a JS
            // fallback {cap:true} by se rozešel se serverem (nález prověrky 23.8.)
            ['id' => 'Sluchátka', 'manuf' => '', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false, 'colors' => AFX_ANDROID_COLORS, 'models' => []],
            ['id' => 'Herní konzole', 'manuf' => '', 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => AFX_COMPUTER_COLORS, 'models' => []],
        ]);
    }
    return $types;
}

function afxProductProcessors(): array {
    return [
        'AMD' => AFX_PROCESSORS_AMD,
        'Intel' => AFX_PROCESSORS_INTEL,
        'M chip - ARM' => AFX_PROCESSORS_M_ARM,
    ];
}

function afxProductProcessorFamiliesForType(array $t): array {
    return (($t['manuf'] ?? '') === 'Apple')
        ? ['Intel', 'M chip - ARM']
        : ['AMD', 'Intel'];
}

function afxProductHasProcessorFields(string $typeId, string $model = ''): bool {
    $hay = mb_strtolower(trim($typeId . ' ' . $model));
    if ($hay === '') return false;
    foreach (['macbook', 'notebook', 'laptop', 'počítač', 'pocitac', 'computer', 'desktop', 'pc', 'imac', 'mac mini', 'mac studio', 'mac pro'] as $needle) {
        if (str_contains($hay, $needle)) return true;
    }
    return false;
}

/** Která pole dávají u typu smysl (pokračování „polí podle typu", 23.8.2026):
 *  battery = jen zařízení s baterií — stolní počítače (iMac, Mac mini/Studio/Pro,
 *            Počítač/desktop) a síťové krabičky (Apple TV, HomePod) ji nemají;
 *  ram     = telefony/tablety/počítače/konzole — hodinky, sluchátka ani TV krabičky
 *            se podle RAM neprodávají.
 *  Úložiště řídí stávající příznak $t['cap'] (Apple Watch, AirPods, HomePod,
 *  Hodinky a Sluchátka ho nemají). Neznámé vlastní typy zůstávají povolné. */
function afxProductFieldRelevance(array $t, string $model): array {
    if (!empty($t['accessory'])) return ['battery' => false, 'ram' => false];
    $id = mb_strtolower(trim((string)($t['id'] ?? '')));
    $hay = mb_strtolower(trim((string)($t['id'] ?? '') . ' ' . $model));
    $desktop = $id === 'pc';
    foreach (['imac', 'mac mini', 'mac studio', 'mac pro', 'počítač', 'pocitac', 'desktop'] as $needle) {
        if (str_contains($hay, $needle)) { $desktop = true; break; }
    }
    $noBattery = $desktop || in_array($id, ['apple tv', 'homepod'], true);
    $noRam = in_array($id, ['apple watch', 'hodinky', 'airpods', 'sluchátka', 'apple tv', 'homepod'], true);
    // velikost + konektivita dávají smysl u VŠECH hodinek, materiál a sklo jen
    // u Apple Watch (u Garminu by to byl balast). Zrcadlo v products.php::fieldRelevance().
    return ['battery' => !$noBattery, 'ram' => !$noRam,
            'watch' => afxProductIsWatch($t, $model), 'watchCase' => afxProductIsAppleWatch($t, $model)];
}

/** Apple Watch — typ má příznak 'watch', nebo to prozradí název (ruční zadání). */
function afxProductIsAppleWatch(array $t, string $model = ''): bool {
    if (!empty($t['accessory'])) return false;
    if (!empty($t['watch'])) return true;
    return str_contains(mb_strtolower(trim((string)($t['id'] ?? '') . ' ' . $model)), 'apple watch');
}
/** Hodinky obecně: Apple Watch + typ „Hodinky" cizích značek. */
function afxProductIsWatch(array $t, string $model = ''): bool {
    if (afxProductIsAppleWatch($t, $model)) return true;
    if (!empty($t['accessory'])) return false;
    return mb_strtolower(trim((string)($t['id'] ?? ''))) === 'hodinky';
}

/** Kam patří pole jader/grafiky (přání 23.8.2026):
 *  'apple' = Apple počítač (MacBook, iMac, Mac mini/Studio/Pro) → Jader CPU + Jader GPU,
 *  'pc'    = běžný notebook/PC (ne-Apple)                       → Jader CPU + Grafická karta,
 *  ''      = ostatní typy (telefon, tablet, hodinky, konzole…)  → žádné z těchto polí. */
function afxProductCoreFieldsMode(array $t, string $model): string {
    if (!empty($t['accessory'])) return '';
    if (!afxProductHasProcessorFields((string)($t['id'] ?? ''), $model)) return '';
    if (($t['manuf'] ?? '') === 'Apple') return 'apple';
    $hay = mb_strtolower(trim((string)($t['id'] ?? '') . ' ' . $model));
    foreach (['macbook', 'imac', 'mac mini', 'mac studio', 'mac pro'] as $needle) {
        if (str_contains($hay, $needle)) return 'apple';
    }
    return 'pc';
}

function afxProcessorDisplay(string $family, string $model): string {
    $family = trim($family);
    $model = trim($model);
    if ($family === '') return '';
    if ($model === '') return $family;
    $lowModel = mb_strtolower($model);
    if ($family !== 'M chip - ARM' && str_contains($lowModel, mb_strtolower($family))) {
        return $model;
    }
    if ($family === 'M chip - ARM') {
        if (preg_match('/^(apple\s+)?m\d/iu', $model)) return $model;
        return 'Apple ' . $model;
    }
    return $family . ' ' . $model;
}

function afxProductSpecText(string $value): string {
    $value = mb_strtolower($value);
    $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

function afxProductTitleHasProcessor(string $titleBase, string $processor): bool {
    $hay = afxProductSpecText($titleBase);
    $needle = afxProductSpecText($processor);
    if ($hay === '' || $needle === '') return false;
    $needleNoBrand = trim(preg_replace('/^(apple|amd|intel)\s+/u', '', $needle) ?? $needle);
    if (preg_match('/\bm\d(?:\s+(?:pro|max|ultra))?\b/u', $needle, $m) && str_contains($hay, $m[0])) return true;
    return str_contains($hay, $needle) || ($needleNoBrand !== '' && str_contains($hay, $needleNoBrand));
}

function afxProductProcessorTitlePart(string $titleBase, string $processor): string {
    if ($processor === '' || afxProductTitleHasProcessor($titleBase, $processor)) return '';
    $part = $processor;
    if (preg_match('/^(Intel|AMD|Apple)\s+/u', $part, $m)) {
        $hay = ' ' . afxProductSpecText($titleBase) . ' ';
        if (str_contains($hay, ' ' . mb_strtolower($m[1]) . ' ')) {
            $part = preg_replace('/^(Intel|AMD|Apple)\s+/u', '', $part) ?? $part;
        }
    }
    return trim($part);
}

function afxProductTypeMatchesCategory(array $t, string $categoryCode): bool {
    if ($categoryCode === '') return false;
    if (($t['k'] ?? '') === $categoryCode) return true;
    return in_array($categoryCode, $t['kmatch'] ?? [], true);
}

function afxProductTypeById(string $id, string $manufacturer = ''): array {
    $id = trim($id);
    $manufacturer = trim($manufacturer);
    $legacyBrandTypes = array_diff(afxProductManufacturers(), ['Apple']);
    if ($manufacturer === '' && in_array($id, $legacyBrandTypes, true)) {
        $manufacturer = $id;
        $id = 'Telefon';
    } elseif ($manufacturer === '' && in_array($id, ['MacBook Pro', 'MacBook Air'], true)) {
        $manufacturer = 'Apple';
        $id = 'MacBook';
    }
    if ($manufacturer === '') {
        foreach (afxProductAccessoryTypes() as $t) {
            if ($t['id'] === $id) return $t;
        }
    }
    foreach (afxProductTypes() as $t) {
        if ($t['id'] === $id && $manufacturer !== '' && $t['manuf'] === $manufacturer) return $t;
    }
    foreach (afxProductTypes() as $t) {
        if ($t['id'] === $id && ($t['manuf'] ?? '') === '') {
            $t['manuf'] = $manufacturer;
            return $t;
        }
    }
    foreach (afxProductTypes() as $t) {
        if ($t['id'] === $id) return $t;
    }
    // vlastní (neznámý) typ — jako GENERIC_TYPE v appce
    return ['id' => $id, 'manuf' => $manufacturer, 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false, 'colors' => [], 'models' => []];
}

/**
 * Je produkt NOTEBOOK (jakékoli značky)? Rozhoduje o formátu cenovky: notebooky se
 * tisknou na VELKÝ štítek na šířku, stejně jako MacBooky (v4.6.2, 28. 11. 2026).
 * Dřív velký formát dostal jen kus s „MacBook" v názvu — Lenovo, Dell, HP, Galaxy
 * Book… vyjížděly na malém štítku jako telefony.
 * Pořadí: (1) uložený „Typ zařízení", (2) slovo MacBook/notebook/laptop v názvu,
 * (3) model z katalogu notebooků (starší kusy bez uloženého typu).
 * Stolní počítače (iMac, Mac mini, Počítač) sem záměrně nepatří.
 */
function afxProductIsLaptop(string $typ, string $nazev, string $title = '', string $model = ''): bool {
    $typLow = mb_strtolower(trim($typ));
    if (in_array($typLow, ['notebook', 'macbook', 'macbook pro', 'macbook air', 'laptop'], true)) { return true; }
    // jiný výslovně uložený typ (Telefon, Tablet, Počítač…) má přednost před hádáním z názvu
    $typKnown = $typLow !== '';
    $hay = mb_strtolower($nazev . ' ' . $title . ' ' . $model);
    if (str_contains($hay, 'macbook')) { return true; }
    if ($typKnown) { return false; }
    if (preg_match('/\b(notebook|laptop|ultrabook)\b/u', $hay) === 1) { return true; }
    static $models = null;
    if ($models === null) {
        $models = [];
        foreach (AFX_BRAND_MODELS as $types) {
            foreach ($types['Notebook'] ?? [] as $m) {
                // „XPS 13 9310 (2020/2021)" → „xps 13 9310"; moc krátké názvy by chytaly cizí produkty
                $m = mb_strtolower(trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', (string)$m)));
                if (mb_strlen($m) >= 6) { $models[$m] = true; }
            }
        }
    }
    foreach ($models as $m => $_) {
        if (str_contains($hay, $m)) { return true; }
    }
    return false;
}

function afxProductCategoryCode(array $t, string $model): string {
    $id = (string)($t['id'] ?? '');
    if (($t['manuf'] ?? '') === 'Apple' && $id === 'MacBook') {
        $low = mb_strtolower($model);
        if (str_contains($low, 'macbook air')) return 'K00144';
        if (str_contains($low, 'macbook pro')) return 'K00143';
    }
    return (string)($t['k'] ?? '');
}

function afxProductDisplayModel(array $t, string $model): string {
    $typeId = trim((string)($t['id'] ?? ''));
    $manufacturer = trim((string)($t['manuf'] ?? ''));
    $displayModel = trim($model);
    if ($displayModel === '') return '';
    $lowModel = mb_strtolower($displayModel);
    if ($typeId !== '' && str_starts_with($lowModel, mb_strtolower($typeId))) return $displayModel;
    if ($manufacturer !== '' && str_starts_with($lowModel, mb_strtolower($manufacturer))) return $displayModel;
    if ($manufacturer !== '' && $manufacturer !== 'Apple') return $displayModel;
    if ($typeId !== '') return $typeId . ' ' . $displayModel;
    return $displayModel;
}

function afxProductTitleModel(array $t, string $displayModel): string {
    $manufacturer = trim((string)($t['manuf'] ?? ''));
    if ($manufacturer !== '' && $manufacturer !== 'Apple'
        && !str_starts_with(mb_strtolower($displayModel), mb_strtolower($manufacturer))) {
        return $manufacturer . ' ' . $displayModel;
    }
    return $displayModel;
}

function afxProductAccessoryModelText(array $t, string $model, string $forModel, string $property): string {
    if (empty($t['accessory'])) return $model;
    $base = trim($model) !== '' ? trim($model) : trim((string)($t['id'] ?? ''));
    $forModel = trim($forModel);
    $property = trim($property);
    $parts = [$base];
    if ($forModel !== '') $parts[] = 'pro ' . $forModel;
    if ($property !== '') $parts[] = $property;
    return trim(implode(' ', array_filter($parts, static fn($p) => $p !== '')));
}

/**
 * Složení kompletního „řádku" produktu z polí formuláře — port form_row()+build_title().
 * $in: typ, model, cap, color, grade (celý label nebo token), battery, price, serial,
 *      ram, cpu, gpu, processor_family, processor_model, rocnik, generace, sold(bool), stock_key, image_url,
 *      pcr_status, pcr_text, code (hotový product_code), added (Y-m-d H:i)
 * Vrací: ['title', 'short_desc', 'assoc' => klíče raw_csv, 'manuf', 'k', 'grade_token', 'display_model']
 */
function afxProductAssemble(array $in): array {
    // PC komponenty mají vlastní kolonky i skladbu názvu (v4.7.0)
    if ((string)($in['catalog_mode'] ?? '') === 'component') return afxProductAssembleComponent($in);
    $t = afxProductTypeById(trim((string)($in['typ'] ?? '')), trim((string)($in['manufacturer'] ?? '')));
    if ((string)($in['catalog_mode'] ?? '') === 'accessory') {
        $t['accessory'] = true;
        $t['cap'] = false;
        $t['ram'] = false;
        $t['gen'] = false;
        $t['manuf'] = '';
        $t['k'] = '';
    }
    $model = trim((string)($in['model'] ?? ''));
    $accessoryForModel = trim((string)($in['accessory_for_model'] ?? ''));
    $accessoryProperty = trim((string)($in['accessory_property'] ?? ''));
    $accessoryNote = trim((string)($in['accessory_note'] ?? ''));
    $cap = $t['cap'] ? trim((string)($in['cap'] ?? '')) : '';
    $color = trim((string)($in['color'] ?? ''));
    // RAM/jádra bere KAŽDÝ typ (mají je i telefony/tablety/konzole — přání 31.7.);
    // příznak $t['ram'] už neřídí VSTUP, jen „macový" formát názvu (X/Y SSD) níže.
    $ram = trim((string)($in['ram'] ?? ''));
    $cpu = trim((string)($in['cpu'] ?? ''));
    $gpu = trim((string)($in['gpu'] ?? ''));
    $gpuModel = trim((string)($in['gpu_model'] ?? ''));
    // Jádra/grafika jen tam, kam patří: Mac = Jader CPU+GPU, běžný notebook/PC =
    // Jader CPU + Grafická karta, ostatní typy nic (přání 23.8.2026).
    $coreMode = afxProductCoreFieldsMode($t, $model);
    if ($coreMode === '') { $cpu = ''; $gpu = ''; $gpuModel = ''; }
    elseif ($coreMode === 'apple') { $gpuModel = ''; }
    else { $gpu = ''; }
    $processorFamily = trim((string)($in['processor_family'] ?? ''));
    if (!in_array($processorFamily, afxProductProcessorFamiliesForType($t), true) || !afxProductHasProcessorFields((string)$t['id'], $model)) {
        $processorFamily = '';
    }
    $processorModel = $processorFamily !== '' ? trim((string)($in['processor_model'] ?? '')) : '';
    $processorDisplay = afxProcessorDisplay($processorFamily, $processorModel);
    $bat = trim((string)($in['battery'] ?? ''));
    $bat = rtrim(str_replace('%', '', $bat));   // ukládá se bez %, do CSV s " %"
    $bat = trim($bat);
    // Baterie/RAM jen kde dávají smysl (stolní počítače baterii nemají, hodinky RAM…)
    $fieldRel = afxProductFieldRelevance($t, $model);
    if (!$fieldRel['battery']) { $bat = ''; }
    if (!$fieldRel['ram']) { $ram = ''; }
    // Hodinková pole. Pojistka: u ne-hodinek se zahodí, aby je přepnutí typu
    // ve formuláři nepřeneslo na iPhone.
    $watchSize  = trim((string)($in['watch_size'] ?? ''));
    $watchConn  = trim((string)($in['watch_conn'] ?? ''));
    $watchCase  = trim((string)($in['watch_case'] ?? ''));
    $watchGlass = trim((string)($in['watch_glass'] ?? ''));
    if (empty($fieldRel['watch']))     { $watchSize = ''; $watchConn = ''; }
    if (empty($fieldRel['watchCase'])) { $watchCase = ''; $watchGlass = ''; }
    $rocnik = trim((string)($in['rocnik'] ?? ''));
    $generace = $t['gen'] ? trim((string)($in['generace'] ?? '')) : '';
    if (!empty($t['accessory'])) {
        $cap = $ram = $cpu = $gpu = $gpuModel = $processorFamily = $processorModel = $processorDisplay = $bat = $rocnik = $generace = '';
        $watchSize = $watchConn = $watchCase = $watchGlass = '';
    } else {
        $accessoryForModel = $accessoryProperty = $accessoryNote = '';
    }
    $sold = !empty($in['sold']);
    $priceStr = trim((string)($in['price'] ?? ''));

    // grade: „A – jako nové" → „A"; prázdné → „A" (přesně grade_val() z appky)
    $gradeRaw = trim((string)($in['grade'] ?? ''));
    $gradeToken = $gradeRaw !== '' ? trim(explode(' ', $gradeRaw)[0]) : 'A';

    $displayModel = afxProductDisplayModel($t, $model);
    $displayModel = afxProductAccessoryModelText($t, $displayModel, $accessoryForModel, $accessoryProperty);
    $titleModel = afxProductTitleModel($t, $displayModel);
    $categoryCode = afxProductCategoryCode($t, $displayModel);

    // build_title()
    if ($t['ram']) {
        // Mac: PŘESNÁ parita s appkou — „32 GB/512 GB SSD"
        if ($ram !== '' && $cap !== '') { $mem = $ram . '/' . $cap . ' SSD'; }
        elseif ($ram !== '') { $mem = $ram . ' RAM'; }
        else { $mem = $cap; }
    } else {
        // ostatní typy: RAM bez „SSD" žargonu — „8 GB RAM 256 GB"
        $memParts = [];
        if ($ram !== '') { $memParts[] = $ram . ' RAM'; }
        if ($cap !== '') { $memParts[] = $cap; }
        $mem = implode(' ', $memParts);
    }
    $coresParts = [];
    if ($cpu !== '') $coresParts[] = $cpu . ' CPU';
    if ($gpu !== '') $coresParts[] = $gpu . ' GPU';
    $cores = implode(' ', $coresParts);
    $specParts = [];
    $processorTitlePart = afxProductProcessorTitlePart($titleModel, $processorDisplay);
    if ($processorTitlePart !== '') $specParts[] = $processorTitlePart;
    if ($cores !== '' && $mem !== '') { $specParts[] = $cores . ', ' . $mem; }
    elseif ($cores !== '' || $mem !== '') { $specParts[] = $cores !== '' ? $cores : $mem; }
    $spec = implode(', ', $specParts);
    // Stav (grade) do NÁZVU nepatří (přání 1.8.2026) — zůstává jen v parametru
    // [PARAMETER "Stav"], v popisu a v buňce Stav (CRM tabulka i e-shop).
    // Do NÁZVU jde jen velikost a konektivita — 41 vs 45 mm a GPS vs Cellular
    // rozhodují o ceně a lidé to tak hledají. Materiál a sklo zůstávají v parametrech.
    $watchTitle = trim($watchSize . ' ' . $watchConn);
    $titleParts = array_filter([$titleModel, $spec, $watchTitle, $color], static fn($p) => $p !== '');
    $title = trim(implode(' ', $titleParts));

    // SHORT_DESCRIPTION — pořadí přesně dle form_row()
    $sd = [];
    if ($gradeToken !== '') $sd[] = 'Stav: ' . $gradeToken;
    if ($bat !== '') $sd[] = 'Kondice baterie: ' . $bat . ' %';
    if ($processorDisplay !== '') $sd[] = 'Procesor: ' . $processorDisplay;
    if ($cpu !== '') $sd[] = 'Jader CPU: ' . $cpu;
    if ($gpu !== '') $sd[] = 'Jader GPU: ' . $gpu;
    if ($gpuModel !== '') $sd[] = 'Grafická karta: ' . $gpuModel;
    if ($ram !== '') $sd[] = 'RAM: ' . $ram;
    if ($cap !== '') $sd[] = 'Úložiště: ' . $cap;
    if ($accessoryForModel !== '') $sd[] = 'Pro model: ' . $accessoryForModel;
    if ($accessoryProperty !== '') $sd[] = 'Vlastnost: ' . $accessoryProperty;
    if ($accessoryNote !== '') $sd[] = 'Vlastní text: ' . $accessoryNote;
    if ($watchSize !== '') $sd[] = 'Velikost pouzdra: ' . $watchSize;
    if ($watchConn !== '') $sd[] = 'Konektivita: ' . $watchConn;
    if ($watchCase !== '') $sd[] = 'Materiál pouzdra: ' . $watchCase;
    if ($watchGlass !== '') $sd[] = 'Krycí sklo: ' . $watchGlass;
    if ($color !== '') $sd[] = 'Barva: ' . $color;
    if ($rocnik !== '') $sd[] = 'Ročník: ' . $rocnik;
    if ($generace !== '') $sd[] = 'Generace: ' . $generace;
    // AppleFix NENÍ plátce DPH — zvláštní režim podle §90 zákona o DPH může uplatnit
    // jen plátce, u neplátce by to bylo nepravdivé tvrzení (oprava 30.9.2026).
    // Věta se přidává VŠEM kusům, i novým doplňkům (ochranná skla, obaly), takže
    // nesmí tvrdit nic o stavu zboží — ten je vedle v „Stav:" a v parametrech.
    // Jde i do feedů pro Heureku a Zboží.cz, proto musí být přesná (4.10.2026).
    $sd[] = 'Neplátce DPH — cena je konečná';
    $shortDesc = implode(' | ', $sd);

    $stockVal = $sold ? '0' : '1';
    $stockKey = (string)($in['stock_key'] ?? '');
    $code = (string)($in['code'] ?? '');
    $added = (string)($in['added'] ?? date('Y-m-d H:i'));
    $pcrStatus = (string)($in['pcr_status'] ?? '');
    $pcrText = (string)($in['pcr_text'] ?? '');

    $assoc = [
        '[PRODUCT_CODE]' => $code,
        '[ACTIVE_YN]' => '1',
        '[TITLE]' => $title,
        '[MANUFACTURER]' => $t['manuf'],
        '[CATEGORIES]' => $categoryCode,
        '[AVAILABILITY]' => $sold ? 'Vyprodáno' : 'Skladem',
        '[STOCK]' => $stockVal,
        '[PRICE_ORIGINAL "Výchozí"]' => $priceStr,
        '[IS_PRICES_WITH_VAT_YN]' => '1',
        '[VAT]' => '0',
        '[SHORT_DESCRIPTION]' => $shortDesc,
        '[PARAMETER "Výrobce"]' => $t['manuf'],
        '[PARAMETER "Typ zařízení"]' => (string)$t['id'],
        '[PARAMETER "Model"]' => $displayModel,
        '[PARAMETER "Kapacita"]' => $cap,
        '[PARAMETER "Pro model"]' => $accessoryForModel,
        '[PARAMETER "Vlastnost"]' => $accessoryProperty,
        '[PARAMETER "Vlastní text"]' => $accessoryNote,
        '[PARAMETER "Velikost pouzdra"]' => $watchSize,
        '[PARAMETER "Konektivita"]' => $watchConn,
        '[PARAMETER "Materiál pouzdra"]' => $watchCase,
        '[PARAMETER "Krycí sklo"]' => $watchGlass,
        '[PARAMETER "Barva"]' => $color,
        '[PARAMETER "Stav"]' => $gradeToken,
        '[PARAMETER "Baterie"]' => $bat !== '' ? $bat . ' %' : '',
        '[STOCK_STOCK "karlin"]' => $stockKey === 'karlin' ? $stockVal : '',
        '[STOCK_STOCK "vaclavak"]' => $stockKey === 'vaclavak' ? $stockVal : '',
        '[PARAMETER "RAM"]' => $ram,
        '[PARAMETER "Výrobce procesoru"]' => $processorFamily,
        '[PARAMETER "Procesor"]' => $processorDisplay,
        'PRIDANO' => $added,
        'PRODUKT_TYP' => (string)$t['id'],
        'CPU_JADRA' => $cpu,
        'GPU_JADRA' => $gpu,
        '[PARAMETER "Grafická karta"]' => $gpuModel,
        'PROCESOR_TYP' => $processorFamily,
        'PROCESOR_MODEL' => $processorModel,
        '[PARAMETER "Ročník"]' => $rocnik,
        '[PARAMETER "Generace"]' => $generace,
        'PCR_DATUM' => ($pcrStatus !== '' && $pcrStatus !== 'notimei') ? $added : '',
        'PCR_VYSLEDEK' => $pcrText,
        '[IMAGES]' => (string)($in['image_url'] ?? ''),
    ];
    // Příslušenství si nese příznak (v4.7.0): editace i detail pak nemusí hádat z typu —
    // „Sluchátka" jsou typ příslušenství i zařízení a podle názvu se rozlišit nedají.
    if (!empty($t['accessory'])) { $assoc['KATALOG_REZIM'] = 'accessory'; }

    return [
        'title' => $title,
        'short_desc' => $shortDesc,
        'assoc' => $assoc,
        'manuf' => $t['manuf'],
        'k' => $categoryCode,
        'grade_token' => $gradeToken,
        'display_model' => $displayModel,
        'battery_csv' => $bat !== '' ? $bat . ' %' : '',
    ];
}

/* ── VLASTNÍ HODNOTY KATALOGU (přání 23.8.2026) ────────────────────────────
   Co se jednou vyplní přes „✏️ Vlastní…" (výrobce, typ, model, barva, vlastnost,
   model procesoru, grafická karta), uloží se do product_catalog_custom a od té
   chvíle je to normální položka nabídky — příště se nemusí psát znovu.
   Kontext drží, kam hodnota patří: typ → výrobce, model/barva → „výrobce|typ",
   model procesoru → rodina. Duplicitám brání UNIQUE klíč (INSERT IGNORE). */

function afxEnsureCatalogCustomTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    // DDL nikdy uvnitř transakce (implicitní COMMIT v MariaDB) — zkusí se příště
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        if ($pdo->query("SHOW TABLES LIKE 'product_catalog_custom'")->fetch()) { return; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS product_catalog_custom (
            id INT AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(32) NOT NULL,
            context VARCHAR(160) NOT NULL DEFAULT '',
            value VARCHAR(190) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_kind_ctx_val (kind, context, value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    } catch (Throwable $e) { error_log('afxEnsureCatalogCustomTable: ' . $e->getMessage()); }
}

/** Všechny vlastní hodnoty najednou: ['kind' => ['context' => [hodnoty…]]].
 *  Při výpadku DB vrací [] — formulář pak jede jen s vestavěnými seznamy. */
function afxCatalogCustomAll(bool $refresh = false): array {
    global $pdo;
    static $cache = null;
    if ($cache !== null && !$refresh) return $cache;
    $cache = [];
    try {
        afxEnsureCatalogCustomTable();
        foreach ($pdo->query("SELECT kind, context, value FROM product_catalog_custom ORDER BY value") as $r) {
            $cache[(string)$r['kind']][(string)$r['context']][] = (string)$r['value'];
        }
    } catch (Throwable $e) { error_log('afxCatalogCustomAll: ' . $e->getMessage()); }
    return $cache;
}

/** Case-insensitive „hodnota už v seznamu je" — ať se vedle „Black" neregistruje
 *  „black" (UNIQUE v DB je díky kolaci case-insensitive, PHP in_array není). */
function afxCatalogListHas(array $list, string $value): bool {
    $needle = mb_strtolower(trim($value));
    foreach ($list as $item) {
        if (mb_strtolower(trim((string)$item)) === $needle) return true;
    }
    return false;
}

function afxCatalogCustomAdd(string $kind, string $context, string $value): void {
    global $pdo;
    $value = trim($value);
    $context = trim($context);
    // nikdy neuložit placeholder „✏️ Vlastní…" ani nesmyslně dlouhý text
    if ($value === '' || mb_strlen($value) > 190 || mb_strlen($context) > 160
        || str_contains($value, 'Vlastní…') || str_contains($value, '✏️')) return;
    try {
        afxEnsureCatalogCustomTable();
        $st = $pdo->prepare("INSERT IGNORE INTO product_catalog_custom (kind, context, value) VALUES (?, ?, ?)");
        $st->execute([$kind, $context, $value]);
        // Nová hodnota musí být vidět hned i ve zbytku tohoto požadavku — jinak
        // by ji čtení z paměti (statická cache) přehlédlo a další kontrola v téže
        // zakázce/produktu by ji registrovala znovu.
        if ($st->rowCount() > 0) afxCatalogCustomAll(true);
    } catch (Throwable $e) { error_log('afxCatalogCustomAdd: ' . $e->getMessage()); }
}

/** Po ÚSPĚŠNÉM uložení produktu zapíše všechny použité vlastní hodnoty do nabídky.
 *  Porovnává jen proti vestavěným seznamům — duplicity vůči dřívějším vlastním
 *  hodnotám odchytí UNIQUE klíč. */
function afxCatalogRegisterCustomValues(array $in, string $catalogMode): void {
    $typ = trim((string)($in['typ'] ?? ''));
    $color = trim((string)($in['color'] ?? ''));
    if ($catalogMode === 'component') {
        // Komponenty: výrobce, typ, model (našeptávač) a vlastní hodnoty kolonek.
        $def = afxProductComponentTypeById($typ);
        $typ = (string)$def['id'];   // kanonická podoba vestavěného typu
        $manuf = trim((string)($in['manufacturer'] ?? ''));
        $model = trim((string)($in['model'] ?? ''));
        if ($manuf !== '' && !afxCatalogListHas(AFX_COMPONENT_MANUFACTURERS, $manuf)) {
            afxCatalogCustomAdd('component_manufacturer', '', $manuf);
        }
        if ($typ === '' || str_contains($typ, '|')) return;
        if (!empty($def['custom'])) afxCatalogCustomAdd('component_type', '', $typ);
        // našeptávač modelů bez zopakovaného výrobce („Kingston Fury Beast" → „Fury Beast")
        $model = trim(preg_replace('/\s+/u', ' ', str_replace('|', ' ', $model)) ?? '');
        if ($manuf !== '' && mb_strtolower($model) === mb_strtolower($manuf)) {
            $model = '';
        } elseif ($manuf !== '' && str_starts_with(mb_strtolower($model), mb_strtolower($manuf) . ' ')) {
            $model = trim(mb_substr($model, mb_strlen($manuf)));
        }
        if ($model !== '') afxCatalogCustomAdd('component_model', $typ, $model);
        $values = afxProductComponentValues($def, $in['component'] ?? []);
        foreach ($def['fields'] ?? [] as $f) {
            // jen kolonky s nabídkou a povoleným „Vlastní…" — volný text se nepamatuje
            if (empty($f['options']) || empty($f['custom'])) continue;
            $v = (string)($values[(string)$f['key']] ?? '');
            if ($v !== '' && !afxCatalogListHas($f['options'], $v)) {
                afxCatalogCustomAdd('component_field', $typ . '|' . $f['key'], $v);
            }
        }
        if ($color !== '' && !empty($def['color']) && !afxCatalogListHas(AFX_COMPUTER_COLORS, $color)) {
            afxCatalogCustomAdd('component_color', '', $color);
        }
        return;
    }
    if ($catalogMode === 'accessory') {
        if ($typ !== '' && !afxCatalogListHas(array_column(afxProductAccessoryTypes(), 'id'), $typ)) {
            afxCatalogCustomAdd('accessory_type', '', $typ);
        }
        $prop = trim((string)($in['accessory_property'] ?? ''));
        if ($prop !== '' && !afxCatalogListHas(AFX_ACCESSORY_PROPERTIES, $prop)) {
            afxCatalogCustomAdd('accessory_property', '', $prop);
        }
        if ($color !== '' && !afxCatalogListHas(AFX_ACCESSORY_COLORS, $color)) {
            afxCatalogCustomAdd('accessory_color', '', $color);
        }
        return;
    }
    $manuf = trim((string)($in['manufacturer'] ?? ''));
    $model = trim((string)($in['model'] ?? ''));
    // Kanonizace: „apple"/„iphone" napsané ručně = vestavěné „Apple"/„iPhone".
    // Bez ní by malá písmena obešla kontrolu vestavěných hodnot a model by se
    // porovnával proti prázdnému generickému defu (a registroval zbytečně).
    foreach (afxProductManufacturers() as $bm) {
        if (mb_strtolower($bm) === mb_strtolower($manuf)) { $manuf = $bm; break; }
    }
    foreach (afxProductTypes() as $bt) {
        if (mb_strtolower((string)$bt['id']) === mb_strtolower($typ)) { $typ = (string)$bt['id']; break; }
    }
    if ($manuf !== '' && !afxCatalogListHas(afxProductManufacturers(), $manuf)) {
        afxCatalogCustomAdd('manufacturer', '', $manuf);
    }
    if ($typ !== '') {
        $known = false;
        foreach (afxProductTypes() as $t) {
            if ($t['id'] === $typ && (($t['manuf'] ?? '') === $manuf || ($t['manuf'] ?? '') === '')) { $known = true; break; }
        }
        if (!$known) afxCatalogCustomAdd('type', $manuf, $typ);
    }
    $t = afxProductTypeById($typ, $manuf);
    // Model/barva jen s úplným kontextem: bez typu by vznikl sirotčí řádek („Manuf|"),
    // který merge navždy přeskočí. A „|" odděluje výrobce a typ — hodnota, která ho
    // obsahuje, by kontext rozbila (prakticky nenastane, radši se přeskočí).
    if ($typ !== '' && !str_contains($manuf, '|') && !str_contains($typ, '|')) {
        if ($model !== '' && !afxCatalogListHas($t['models'] ?? [], $model)) {
            afxCatalogCustomAdd('model', $manuf . '|' . $typ, $model);
        }
        if ($color !== '' && !afxCatalogListHas($t['colors'] ?? [], $color)) {
            afxCatalogCustomAdd('color', $manuf . '|' . $typ, $color);
        }
    }
    $fam = trim((string)($in['processor_family'] ?? ''));
    $pm = trim((string)($in['processor_model'] ?? ''));
    if ($fam !== '' && $pm !== '' && !afxCatalogListHas(afxProductProcessors()[$fam] ?? [], $pm)) {
        afxCatalogCustomAdd('processor_model', $fam, $pm);
    }
    // Grafika jen v režimu 'pc' — mimo něj ji afxProductAssemble stejně zahodí,
    // takže by se registrovalo něco, co se do produktu vůbec nezapsalo (ruční POST).
    $gm = trim((string)($in['gpu_model'] ?? ''));
    if ($gm !== '' && afxProductCoreFieldsMode($t, $model) === 'pc' && !afxCatalogListHas(AFX_GPU_MODELS, $gm)) {
        afxCatalogCustomAdd('gpu_model', '', $gm);
    }
}

/** Katalog pro formulář naskladnění = vestavěné seznamy + vlastní hodnoty z DB.
 *  Vlastní typy dostávají syntetický def (custom:true) a vlastní modely/barvy se
 *  slévají do defu svého typu; pro „výrobce|typ" bez defu se klonuje generický. */
function afxProductCatalogMerged(): array {
    $custom = afxCatalogCustomAll();

    $manufacturers = afxProductManufacturers();
    foreach (($custom['manufacturer'][''] ?? []) as $v) {
        if (!afxCatalogListHas($manufacturers, $v)) $manufacturers[] = $v;
    }

    $types = afxProductTypes();
    foreach (($custom['type'] ?? []) as $ctx => $vals) {
        foreach ($vals as $v) {
            $exists = false;
            foreach ($types as $t) {
                if ($t['id'] === $v && ($t['manuf'] ?? '') === $ctx) { $exists = true; break; }
            }
            if ($exists) continue;
            $types[] = ['id' => $v, 'manuf' => $ctx, 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false,
                'colors' => in_array($v, ['Notebook', 'Počítač'], true) ? AFX_COMPUTER_COLORS : AFX_ANDROID_COLORS,
                'models' => [], 'custom' => true];
        }
    }
    foreach (['model' => 'models', 'color' => 'colors'] as $kind => $field) {
        foreach (($custom[$kind] ?? []) as $ctx => $vals) {
            $parts = explode('|', $ctx, 2);
            $m = $parts[0] ?? '';
            $ty = trim($parts[1] ?? '');
            if ($ty === '') continue;
            $idx = null; $genericIdx = null;
            foreach ($types as $i => $t) {
                if ($t['id'] !== $ty) continue;
                if (($t['manuf'] ?? '') === $m) { $idx = $i; break; }
                if (($t['manuf'] ?? '') === '' && $genericIdx === null) $genericIdx = $i;
            }
            if ($idx === null && $m !== '' && $genericIdx !== null) {
                $clone = $types[$genericIdx];
                $clone['manuf'] = $m;
                $clone['custom'] = true;
                $types[] = $clone;
                $idx = count($types) - 1;
            } elseif ($idx === null && $genericIdx !== null) {
                $idx = $genericIdx;
            } elseif ($idx === null) {
                $types[] = ['id' => $ty, 'manuf' => $m, 'k' => '', 'cap' => true, 'ram' => false, 'gen' => false,
                    'colors' => AFX_ANDROID_COLORS, 'models' => [], 'custom' => true];
                $idx = count($types) - 1;
            }
            foreach ($vals as $v) {
                if (!afxCatalogListHas($types[$idx][$field], $v)) $types[$idx][$field][] = $v;
            }
        }
    }

    $accessoryColors = AFX_ACCESSORY_COLORS;
    foreach (($custom['accessory_color'][''] ?? []) as $v) {
        if (!afxCatalogListHas($accessoryColors, $v)) $accessoryColors[] = $v;
    }
    $accessoryTypes = afxProductAccessoryTypes();
    foreach ($accessoryTypes as &$at) { $at['colors'] = $accessoryColors; }
    unset($at);
    foreach (($custom['accessory_type'][''] ?? []) as $v) {
        $exists = false;
        foreach ($accessoryTypes as $t) {
            if ($t['id'] === $v) { $exists = true; break; }
        }
        if (!$exists) {
            $accessoryTypes[] = ['id' => $v, 'manuf' => '', 'k' => '', 'cap' => false, 'ram' => false, 'gen' => false,
                'colors' => $accessoryColors, 'models' => [], 'accessory' => true, 'custom' => true];
        }
    }
    $accessoryProperties = AFX_ACCESSORY_PROPERTIES;
    foreach (($custom['accessory_property'][''] ?? []) as $v) {
        if (!afxCatalogListHas($accessoryProperties, $v)) $accessoryProperties[] = $v;
    }

    $processors = afxProductProcessors();
    foreach (($custom['processor_model'] ?? []) as $fam => $vals) {
        if (!isset($processors[$fam])) continue;
        foreach ($vals as $v) {
            if (!afxCatalogListHas($processors[$fam], $v)) $processors[$fam][] = $v;
        }
    }

    $gpuModels = AFX_GPU_MODELS;
    foreach (($custom['gpu_model'][''] ?? []) as $v) {
        if (!afxCatalogListHas($gpuModels, $v)) $gpuModels[] = $v;
    }

    // ── PC komponenty: vestavěné typy + vlastní typy, výrobci, hodnoty kolonek, modely ──
    $componentManufacturers = AFX_COMPONENT_MANUFACTURERS;
    foreach (($custom['component_manufacturer'][''] ?? []) as $v) {
        if (!afxCatalogListHas($componentManufacturers, $v)) $componentManufacturers[] = $v;
    }
    $componentColors = AFX_COMPUTER_COLORS;
    foreach (($custom['component_color'][''] ?? []) as $v) {
        if (!afxCatalogListHas($componentColors, $v)) $componentColors[] = $v;
    }
    $componentTypes = afxProductComponentTypes();
    foreach (($custom['component_type'][''] ?? []) as $v) {
        if (!afxCatalogListHas(array_column($componentTypes, 'id'), $v)) $componentTypes[] = afxProductComponentTypeById($v);
    }
    foreach ($componentTypes as &$ct) {
        $ct['colors'] = $componentColors;
        foreach ($ct['fields'] as &$cf) {
            foreach (($custom['component_field'][$ct['id'] . '|' . $cf['key']] ?? []) as $v) {
                if (!empty($cf['options']) && !afxCatalogListHas($cf['options'], $v)) $cf['options'][] = $v;
            }
        }
        unset($cf);
    }
    unset($ct);
    $componentModels = [];
    foreach (($custom['component_model'] ?? []) as $ctx => $vals) { $componentModels[(string)$ctx] = array_values($vals); }

    return [
        'componentManufacturers' => $componentManufacturers,
        'componentTypes' => $componentTypes,
        'componentColors' => $componentColors,
        'componentModels' => $componentModels,
        'componentGenericFields' => afxProductComponentGenericFields(),
        'manufacturers' => $manufacturers,
        'types' => $types,
        'accessoryTypes' => $accessoryTypes,
        'accessoryColors' => $accessoryColors,
        'accessoryProperties' => $accessoryProperties,
        'processors' => $processors,
        'gpuModels' => $gpuModels,
    ];
}

/* ── NOVÁ ZAKÁZKA: značka a model zařízení ─────────────────────────────────
   Příjmový formulář má vlastní nabídku (značka + model podle typu zařízení).
   Skládala se jen z vestavěného katalogu a číselníku device_brands, takže
   značka/model dopsané rukou (select2 tags) se nikam neuložily a při další
   zakázce se musely psát znovu. Nově se po uložení zakázky zapíšou do
   product_catalog_custom — do stejné tabulky jako vlastní hodnoty ze
   skladu — a od další zakázky jsou v nabídce. Značky jsou pro sklad
   i zakázky společné (kind 'manufacturer'), modely mají vlastní kind
   'order_model' s kontextem „značka|typ zařízení" (Phone, Notebook…),
   protože typy zakázky jsou jiné než typy skladu. */

/** Typ zakázky (Phone/Notebook/PC/Tablet/HDD/Other) pro skladový typ zařízení. */
function crmOrderDeviceTypeKeysForProductType(string $productType): array {
    return match ($productType) {
        'iPhone', 'Telefon' => ['Phone'],
        'iPad', 'Tablet' => ['Tablet'],
        'MacBook', 'Notebook' => ['Notebook'],
        'iMac', 'Mac mini', 'Mac Studio', 'Mac Pro', 'Počítač' => ['PC'],
        default => ['Other'],
    };
}

/** Typy zařízení, které nabízí formulář zakázky (hodnoty <select name="device_type">). */
function crmOrderDeviceTypeKeys(): array {
    return ['Phone', 'Notebook', 'PC', 'Tablet', 'HDD', 'Other'];
}

/** Značky pro formulář zakázky = číselník device_brands + výrobci ze skladu
 *  (vestavění i vlastní). Řazeno přirozeně, bez ohledu na velikost písmen. */
function crmOrderBrands(): array {
    $brands = [];
    if (function_exists('getDeviceBrands')) {
        try { $brands = (array)getDeviceBrands(); } catch (Throwable $e) { $brands = []; }
    }
    foreach (afxProductCatalogMerged()['manufacturers'] as $m) { $brands[] = $m; }
    $out = [];
    foreach ($brands as $b) {
        $b = trim((string)$b);
        if ($b === '' || afxCatalogListHas($out, $b)) continue;
        $out[] = $b;
    }
    natcasesort($out);
    return array_values($out);
}

/** Modely pro formulář zakázky: ['Značka']['Phone'] => [modely].
 *  Skládá se ze skladového katalogu (vč. vlastních modelů) a z modelů
 *  dopsaných dřív přímo v zakázce (kind 'order_model'). */
function crmOrderModelCatalog(): array {
    $catalog = [];
    foreach (afxProductCatalogMerged()['types'] as $type) {
        $brand = trim((string)($type['manuf'] ?? ''));
        $models = array_values(array_filter(array_map('trim', $type['models'] ?? [])));
        if ($brand === '' || empty($models)) continue;
        foreach (crmOrderDeviceTypeKeysForProductType((string)($type['id'] ?? '')) as $orderType) {
            $catalog[$brand][$orderType] = array_values(array_unique(array_merge($catalog[$brand][$orderType] ?? [], $models)));
        }
    }
    foreach ((afxCatalogCustomAll()['order_model'] ?? []) as $ctx => $vals) {
        $parts = explode('|', (string)$ctx, 2);
        $brand = trim($parts[0] ?? '');
        $type = trim($parts[1] ?? '');
        if ($brand === '' || $type === '') continue;
        foreach ($vals as $v) {
            if (!afxCatalogListHas($catalog[$brand][$type] ?? [], $v)) $catalog[$brand][$type][] = (string)$v;
        }
    }
    ksort($catalog, SORT_NATURAL | SORT_FLAG_CASE);
    return $catalog;
}

/** Po ÚSPĚŠNÉM uložení zakázky: značku a model, které v nabídce nebyly,
 *  zapíše do katalogu — od další zakázky se vybírají ze seznamu.
 *  Jednopísmenné hodnoty se ignorují (překlep při psaní, ne značka). */
function crmCatalogRegisterOrderDevice(string $brand, string $deviceType, string $model): void {
    $brand = trim($brand);
    $model = trim($model);
    $deviceType = trim($deviceType);
    if (!in_array($deviceType, crmOrderDeviceTypeKeys(), true)) $deviceType = 'Other';
    // „|" odděluje značku a typ v kontextu — hodnota s ním by kontext rozbila
    if ($brand === '' || mb_strlen($brand) < 2 || str_contains($brand, '|')) return;

    $brands = crmOrderBrands();
    if (!afxCatalogListHas($brands, $brand)) {
        afxCatalogCustomAdd('manufacturer', '', $brand);
    } else {
        // sjednotit zápis („apple" → „Apple"), ať model nesedí pod dvěma značkami
        foreach ($brands as $b) { if (mb_strtolower($b) === mb_strtolower($brand)) { $brand = $b; break; } }
    }
    if ($model === '' || mb_strlen($model) < 2) return;
    $known = crmOrderModelCatalog()[$brand][$deviceType] ?? [];
    if (!afxCatalogListHas($known, $model)) {
        afxCatalogCustomAdd('order_model', $brand . '|' . $deviceType, $model);
    }
}

/** Kanonická hlavička exportu skladu — pro export CSV. */
function afxProductCsvHeader(): array {
    return ['[PRODUCT_CODE]', '[ACTIVE_YN]', '[TITLE]', '[MANUFACTURER]', '[CATEGORIES]', '[AVAILABILITY]',
        '[STOCK]', '[PRICE_ORIGINAL "Výchozí"]', '[IS_PRICES_WITH_VAT_YN]', '[VAT]', '[SHORT_DESCRIPTION]',
        '[PARAMETER "Výrobce"]', '[PARAMETER "Typ zařízení"]', '[PARAMETER "Model"]', '[PARAMETER "Kapacita"]', '[PARAMETER "Pro model"]', '[PARAMETER "Vlastnost"]', '[PARAMETER "Vlastní text"]', '[PARAMETER "Barva"]', '[PARAMETER "Stav"]',
        '[PARAMETER "Baterie"]', '[STOCK_STOCK "karlin"]', '[STOCK_STOCK "vaclavak"]', '[PARAMETER "RAM"]',
        '[PARAMETER "Výrobce procesoru"]', '[PARAMETER "Procesor"]',
        'PRIDANO', 'CPU_JADRA', 'GPU_JADRA', '[PARAMETER "Grafická karta"]', '[PARAMETER "Ročník"]', '[PARAMETER "Generace"]',
        'PCR_DATUM', 'PCR_VYSLEDEK', '[IMAGES]'];
}
