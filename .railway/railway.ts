/**
 * Konfigurasi Railway (Infrastructure as Code).
 *
 * File ini TIDAK dibaca otomatis saat deploy dari GitHub.
 * Setelah `railway login` dan `railway link`, terapkan dengan:
 *   npm install railway
 *   railway config plan
 *   railway config apply
 *
 * Deploy lewat dashboard tetap bisa tanpa file ini: set healthcheck `/`
 * dan mount volume ke `/app/storage` secara manual.
 *
 * Jangan menaruh token di file ini.
 */
import { defineRailway, project, service, volume } from "railway/iac";

export default defineRailway(() => {
  const storage = volume("spn-storage");

  const web = service("spn-pdf", {
    build: {
      builder: "DOCKERFILE",
      dockerfilePath: "Dockerfile",
    },
    healthcheck: "/",
    healthcheckTimeout: 300,
    volumeMounts: {
      "/app/storage": storage,
    },
  });

  return project("spn-pdf", {
    resources: [web, storage],
  });
});
