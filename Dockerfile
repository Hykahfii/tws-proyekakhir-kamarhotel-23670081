# =====================================================================
# Dockerfile  --  Image PHP 8.3 + Apache untuk Proyek Akhir TWS (23670081)
# Melayani API (/auth, /users, /kamar, /reservasi, /logs),
# Client Web (/client/), dan Swagger UI (/docs/) dalam satu container.
# =====================================================================

FROM php:8.3-apache

# Pasang ekstensi PDO MySQL (ekstensi cURL sudah terpasang bawaan di php:8.3-apache)
RUN docker-php-ext-install pdo_mysql

# Aktifkan mod_rewrite & AllowOverride All agar server/.htaccess bekerja
RUN a2enmod rewrite \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

# Atur zona waktu WIB agar timestamp log_api akurat
RUN echo "date.timezone=Asia/Jakarta" > /usr/local/etc/php/conf.d/zona-waktu.ini

# Salin kode backend (termasuk .htaccess), client web, dan dokumentasi Swagger UI
COPY server/ /var/www/html/
COPY client/ /var/www/html/client/
COPY docs/   /var/www/html/docs/

# Pastikan folder cache untuk API pihak ketiga dapat ditulisi oleh Apache (www-data)
RUN mkdir -p /var/www/html/cache && chown -R www-data:www-data /var/www/html/cache

EXPOSE 80
