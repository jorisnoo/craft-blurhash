# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Run tests
test:
    vendor/bin/pest

# Run tests with coverage
test-coverage:
    vendor/bin/pest --coverage

# Run all checks
check: test

# Run the checks GitHub runs, with the installed dependencies
verify:
    composer --no-plugins validate --strict --no-check-publish
    composer audit
    vendor/bin/pest
    bash scripts/test-integration.sh
