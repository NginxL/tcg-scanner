#!/bin/sh
set -e

# Symfony must trust the same reverse proxies as Caddy, otherwise it sees the proxy's address as the client IP.
# CADDY_TRUSTED_PROXIES is space-separated, SYMFONY_TRUSTED_PROXIES comma-separated.
if [ -z "${SYMFONY_TRUSTED_PROXIES:-}" ] && [ -n "${CADDY_TRUSTED_PROXIES:-}" ]; then
	SYMFONY_TRUSTED_PROXIES=$(printf '%s' "$CADDY_TRUSTED_PROXIES" | tr -s ' ' ',')
	export SYMFONY_TRUSTED_PROXIES
fi

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# Display information about the current project
	# Or about an error in project initialization
	php bin/console -V

	# The MATCH_* settings must be in range: stop here with the message instead of failing the first scan
	php bin/console app:match:settings

	if [ -n "${DATABASE_URL:-}" ]; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT_TO_REACH_DATABASE=60
		until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console doctrine:database:create --if-not-exists 2>&1); do
			sleep 1
			ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
			echo "Still waiting for database to be ready... Or maybe the database is not reachable. $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
		done

		if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
			echo 'The database is not up or not reachable:'
			echo "$DATABASE_ERROR"
			exit 1
		else
			echo 'The database is now ready and reachable'
		fi

		if [ "$(find ./migrations -iname '*.php' -print -quit)" ]; then
			php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
		fi
	fi

	# MongoDB indexes, including the vector search index that card matching needs. Tolerant: MongoDB (Atlas
	# local) can take a while to come up, and the app must still start without it. Run
	# "make sf-mongo-indexes" later if the attempts below run out. Idempotent.
	if [ -n "${MONGODB_URI:-}" ]; then
		echo 'Ensuring MongoDB indexes...'
		ATTEMPTS_LEFT_TO_REACH_MONGODB=30
		until MONGODB_ERROR=$(php bin/console doctrine:mongodb:schema:create --collection --index --search-index --no-interaction 2>&1); do
			ATTEMPTS_LEFT_TO_REACH_MONGODB=$((ATTEMPTS_LEFT_TO_REACH_MONGODB - 1))
			if [ $ATTEMPTS_LEFT_TO_REACH_MONGODB -eq 0 ]; then
				echo 'WARNING: could not create the MongoDB indexes, continuing without them. Run "make sf-mongo-indexes" once MongoDB is up.'
				echo "$MONGODB_ERROR"
				break
			fi
			echo "Still waiting for MongoDB... $ATTEMPTS_LEFT_TO_REACH_MONGODB attempts left."
			sleep 2
		done
	fi

	echo 'PHP app ready!'
fi

exec docker-php-entrypoint "$@"
