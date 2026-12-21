Пересоздать временную базу данных
sudo mysql -e "CREATE DATABASE foreverlife_temp_uz CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysqldump --single-transaction --routines --triggers foreverlife_uz | sudo mysql foreverlife_temp_uz
sudo mysql -e "CREATE DATABASE foreverlife_temp_kz CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysqldump --single-transaction --routines --triggers foreverlife_kz | sudo mysql foreverlife_temp_kz

Удалить дубли из uz базы (в скобках аккаунт к удалению)
998884498282 (1428988)
998900330015 (6080955)
998931649492 (2464866)
998933629393 (7163818)
998935043535 (3261948, 7401179)
998935388595 (оба активные, больщая проблема)
998951214600 (3344458)
998974092476 (7905670, 7683496)
998977439262 (5755956)
998977509303 (7554892, 1308488)
998998509806 (1263157, 8757246)
998907286481s (2887484)

Обнулить спонсоров(поле ref) у админов (`group`=6) в uz и kz
update users set ref=null where `group`=6

обнулить ong=null у users.id=1 kz

удалить транзакции несуществующих пользователей (uz, kz)
SELECT * FROM summs
WHERE NOT EXISTS (
SELECT 1 FROM users WHERE users.id = summs.user
);
DELETE FROM summs
WHERE NOT EXISTS (
SELECT 1
FROM users
WHERE users.id = summs.user
);

Импорт пользователей и деревьев
php -d memory_limit=512M artisan legacy:import

Импорт транзакций
php artisan legacy:import-transactions

Импорт регионов
legacy:import-geography

Импорт miti
miti:import-legacy

Импорт отчетов, заказов, путешествий, автобонусов и отметок о подарках
legacy:import-reports
(заказы + активность по последнему пакету: Start 3 мес, Pro 10 мес, Elite 18 мес)
После него пересчитать текущий период
bonuses:recalculate
