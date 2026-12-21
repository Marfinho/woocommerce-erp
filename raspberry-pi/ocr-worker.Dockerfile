# OCR-Worker für Belege (siehe ocr_worker.py). Läuft auf dem Unraid-Server, x86_64, nur CPU.
#
# Bauen:  docker compose -f docker-compose.ocr-worker.yml up -d --build
#
# Die Modelle (PP-OCRv5, Deutsch) werden beim Bauen geladen und liegen danach im Image.
# Zum Bauen braucht der Server Internet, zum Betrieb nur den Weg zum ERP.
FROM python:3.12-slim-bookworm

ENV PYTHONUNBUFFERED=1 \
    PADDLE_PDX_MODEL_SOURCE=huggingface \
    PADDLE_PDX_CACHE_HOME=/opt/paddlex \
    PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK=True

# OpenCV (von PaddleOCR) braucht diese Systembibliotheken.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgl1 libglib2.0-0 libgomp1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY requirements-ocr.txt .
RUN pip install --no-cache-dir -r requirements-ocr.txt

# Modelle vorab laden: Bei einem Fehler hier bricht der Bau ab, nicht erst der erste Beleg.
RUN python -c "from paddleocr import PaddleOCR; PaddleOCR(lang='de', use_doc_orientation_classify=False, use_doc_unwarping=False, use_textline_orientation=False)"

COPY ocr_worker.py .

# Kein Benutzerwechsel nötig: Der Container hat keinen offenen Port und keine Volumes.
CMD ["python", "ocr_worker.py"]
