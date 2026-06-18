#!/bin/bash
# ============================================================
# setup.sh — Jalankan ini sekali untuk setup awal integrasi
# Usage: bash setup.sh
# ============================================================

set -e  # stop jika ada error

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m'

echo -e "${GREEN}=== Smart Hospitality — Setup Integrasi ===${NC}"

# 1. Cek .env
if [ ! -f .env ]; then
    echo -e "${YELLOW}[1/5] File .env tidak ditemukan. Menyalin dari .env.example...${NC}"
    cp .env.example .env
    echo -e "${RED}     PENTING: Edit file .env dan isi APP_KEY tiap service!${NC}"
    echo "     Cara generate APP_KEY: docker run --rm php:8.2-cli php -r \"echo 'base64:'.base64_encode(random_bytes(32));\""
    echo ""
fi

# 2. Pastikan folder service ada
echo -e "${YELLOW}[2/5] Mengecek folder service...${NC}"
for dir in service-reservasi service-kamar service-tamu; do
    if [ ! -d "./$dir" ]; then
        echo -e "${RED}     ERROR: Folder ./$dir tidak ditemukan!${NC}"
        echo "     Pastikan repo tiap service sudah di-clone ke folder yang benar."
        echo "     Sesuaikan 'context' di docker-compose.yml jika nama foldernya berbeda."
        exit 1
    fi
done
echo -e "${GREEN}     Semua folder service ditemukan.${NC}"

# 3. Build & jalankan
echo -e "${YELLOW}[3/5] Build dan jalankan semua container...${NC}"
docker compose up -d --build

# 4. Tunggu DB ready
echo -e "${YELLOW}[4/5] Menunggu database siap...${NC}"
sleep 15

# 5. Jalankan migration tiap service
echo -e "${YELLOW}[5/5] Jalankan migration database...${NC}"
docker exec service_reservasi php artisan migrate --force
docker exec service_kamar     php artisan migrate --force
docker exec service_tamu      php artisan migrate --force

echo ""
echo -e "${GREEN}=== Setup selesai! ===${NC}"
echo ""
echo "Endpoint yang tersedia (semua via API Gateway):"
echo "  GET  http://localhost:8080/health"
echo "  GET  http://localhost:8080/api/v1/reservations"
echo "  POST http://localhost:8080/api/v1/reservations/{id}/checkin"
echo "  GET  http://localhost:8080/api/v1/rooms"
echo "  GET  http://localhost:8080/api/v1/guest-sessions"
echo ""
echo "Cek status container:"
echo "  docker compose ps"
echo ""
echo "Lihat log gateway:"
echo "  docker compose logs -f api_gateway"
