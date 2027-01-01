# The assistant service: it talks to the model, and to the backend through one turn token.
# It has no database access and no JWT secret.
FROM node:24-alpine
WORKDIR /app
# They read the text of uploaded files: PDF, and pictures in Arabic and English.
RUN apk add --no-cache poppler-utils tesseract-ocr tesseract-ocr-data-ara tesseract-ocr-data-eng tesseract-ocr-data-osd
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts
COPY src ./src
USER node
ENV NODE_ENV=production PORT=8080
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --retries=6 CMD wget -qO- http://127.0.0.1:8080/health || exit 1
CMD ["node", "src/main.ts"]
