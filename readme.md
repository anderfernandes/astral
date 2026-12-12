# Astral

## Open Source CRM and POS for Planetariums, Museums and Science Centers

### About

Astral will be a system that will allow non-profit organizations (such as Planetariums, Science Theaters, Science Centers and Museums) to have a database of shows, create events, sell tickets for those events and report sales. The system at first will not process payments online. It requires your organization to have a credit card machine. It is being currently developed by Anderson Fernandes. If you would like to contact me about this project, my Twitter is @anderfernandes1.

### Setup

Build image:

```
docker build -t astral:dev .
```

Run the container with: 

```
docker run -dit --name astral-dev -p 8000:8000 -v ~/astral/dev:/var/www/html localhost/astral:dev
```

The commands above work on `podman` and `container` (Apples Container). Pending testing WSL Container (`wscl`).

If you're using a SQLite database in the container, make sure that he database file (and its parent directory) can be read and written by `www-data:www-data`.

You may set `DB_DATABASE` in `.env` to run the database from a different path of the host machine.

### License

Astral is licensed under the MIT license.
