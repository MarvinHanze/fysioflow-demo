FROM php:8.2-apache
RUN docker-php-ext-install pdo pdo_mysql
RUN a2enmod rewrite
RUN { \
    echo 'display_errors = Off'; \
    echo 'display_startup_errors = Off'; \
    echo 'log_errors = On'; \
    echo 'expose_php = Off'; \
  } > /usr/local/etc/php/conf.d/zz-production-errors.ini
RUN printf '<VirtualHost *:80>\n\
    DocumentRoot /var/www/html\n\
    <Directory /var/www/html>\n\
        AllowOverride All\n\
        Require all granted\n\
    </Directory>\n\
    RewriteEngine On\n\
    RewriteCond %%{REQUEST_URI} ^/fysioflow/(assets)/(.*)$\n\
    RewriteRule ^ /%%1/%%2 [L]\n\
    RewriteRule ^fysioflow/(.*)$ /$1 [L]\n\
</VirtualHost>\n' > /etc/apache2/sites-available/000-default.conf
COPY public/ /var/www/html/
