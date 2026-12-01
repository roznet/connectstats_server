# ConnectStats MCP service: read-only access to a user's activities for Claude (MCP).
#
# Build from the repo root (it needs setup/sample-backfill-activities.json for --demo):
#   docker build -f mcp_server/Dockerfile -t connectstats-mcp .
# Targets:
#   mcp   (default) the service, `python -m connectstats_mcp http` on :8090
#   test  mcp + pytest; runs the tests
FROM python:3.13-slim AS mcp

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 \
    CS_MCP_DEMO_FILE=/app/sample-backfill-activities.json
WORKDIR /app
COPY mcp_server/requirements.txt /app/requirements.txt
RUN pip install --no-cache-dir -r /app/requirements.txt
COPY setup/sample-backfill-activities.json /app/sample-backfill-activities.json
COPY mcp_server/connectstats_mcp /app/connectstats_mcp

USER nobody
EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8090/health')" || exit 1
ENTRYPOINT ["python", "-m", "connectstats_mcp"]
CMD ["http"]

FROM mcp AS test
USER root
COPY mcp_server/requirements-test.txt /app/requirements-test.txt
RUN pip install --no-cache-dir -r /app/requirements-test.txt
COPY mcp_server/tests /app/tests
USER nobody
HEALTHCHECK NONE
ENTRYPOINT ["python", "-m", "pytest", "-q", "-p", "no:cacheprovider", "/app/tests"]
CMD []
