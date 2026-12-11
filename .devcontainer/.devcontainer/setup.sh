{
  "name": "i-ERP 테스트 환경 (PHP + MariaDB + 테스트 메일함)",
  "image": "mcr.microsoft.com/devcontainers/base:ubuntu-24.04",
  "hostRequirements": { "cpus": 2 },
  "postCreateCommand": "bash .devcontainer/setup.sh",
  "postStartCommand": "bash .devcontainer/start.sh",
  "forwardPorts": [8080, 8025],
  "portsAttributes": {
    "8080": { "label": "i-ERP", "onAutoForward": "openBrowser" },
    "8025": { "label": "테스트 메일함 (Mailpit)", "onAutoForward": "notify" }
  }
}
