======= PIC =======

Nama: Rafli M Fauzan
NIM: 102022400318

1. Kenapa service ini mengalami restart loop dengan error vendor/autoload.php tidak ditemukan, serupa dengan service Reservasi-Booking?
2. Bagaimana cara memperbaiki path anonymous volume yang salah (/var/www/vendor seharusnya /var/www/html/vendor) agar folder vendor tidak hilang?
3. Kenapa muncul error MissingAppKeyException pada service ini?
4. Bagaimana cara generate APP_KEY Laravel di dalam container Docker yang sedang berjalan?
5. Kenapa koneksi database terbaca sebagai SQLite (SQLiteConnector) padahal seharusnya menggunakan MySQL?
6. Bagaimana cara memastikan DB_CONNECTION di file .env konsisten dengan environment MySQL yang sudah didefinisikan di docker-compose.yml?
7. Bagaimana cara membaca log Laravel langsung dari dalam container untuk menemukan root cause error 500 pada endpoint guest-sessions?