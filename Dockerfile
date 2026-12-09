FROM ubuntu:focal

RUN mkdir /run/php

RUN apt update

RUN echo 'America/Chicago' > /etc/timezone
RUN apt install -y tzdata --reinstall

RUN apt install -y php-cli php-fpm php-sqlite3 php-gd php-xml nginx-core composer

RUN echo 'extension=sqlite3' >> /etc/php/7.4/php.ini
RUN echo 'clear_env = no' >> /etc/php/7.4/fpm/pool.d/www.conf

COPY nginx.conf /etc/nginx/nginx.conf

WORKDIR /var/www/html

#COPY . .

#RUN mv .env.development .env

#RUN touch database/database.sqlite

#RUN cd vendor && cd.. || composer install --optimize-autoloader

#RUN php artisan storage:link

# RUN php artisan migrate:fresh --seed

#RUN php artisan key:generate

#RUN php artisan config:clear
#RUN php artisan config:cache

RUN nginx -t

EXPOSE 8000

#RUN chown -R www-data:www-data storage bootstrap/cache
#RUN chown www-data:www-data database database.sqlite

CMD /usr/sbin/php-fpm7.4; /usr/sbin/nginx -g "daemon off;"
