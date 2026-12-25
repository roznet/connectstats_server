# ConnectStats MCP service: read-only access to a user's activities for Claude (MCP).
#
# Build from the repo root (it needs setup/sample-backfill-activities.json for --demo):
#   docker build -f mcp_server/Dockerfile -t connectstats-mcp .
# Targets:
#   mcp   (default) the service, `python -m connectstats_mcp http` on :8090
#   test  mcp + pytest; runs the tests
# Pinned by digest, like MySQL: an update is a change to review, not a side effect of a build.
FROM python:3.13.18-slim@sha256:608ead88b4be5e5f73e861b3fc7cc07076c9565a907051140a252e4d7be36534 AS mcp

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 \
    CS_MCP_DEMO_FILE=/app/sample-backfill-activities.json
WORKDIR /app
COPY mcp_server/requirements.txt /app/requirements.txt
# Exact versions and hashes of every package, nothing built from source (mcp_server/README.md, "Dependencies")
RUN pip install --no-cache-dir --require-hashes --only-binary :all: -r /app/requirements.txt
COPY setup/sample-backfill-activities.json /app/sample-backfill-activities.json
COPY mcp_server/connectstats_mcp /app/connectstats_mcp

USER nobody
EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --start-interval=1s CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8090/health')" || exit 1
ENTRYPOINT ["python", "-m", "connectstats_mcp"]
CMD ["http"]

FROM mcp AS test
USER root
COPY mcp_server/requirements-test.txt /app/requirements-test.txt
RUN pip install --no-cache-dir --require-hashes --only-binary :all: -r /app/requirements-test.txt
COPY mcp_server/tests /app/tests
# The cases shared with the calculations in PHP (api/lib/ActivityEfforts.php, ActivityTracks.php)
COPY setup/efforts_cases /app/efforts_cases
COPY setup/tracks_cases /app/tracks_cases
ENV CS_MCP_EFFORTS_CASES=/app/efforts_cases CS_MCP_TRACKS_CASES=/app/tracks_cases
# Those of the days' states and averages, shared with the app's API and the app (setup/health_cases/README.md)
COPY setup/health_cases /app/health_cases
ENV CS_MCP_HEALTH_CASES=/app/health_cases
USER nobody
HEALTHCHECK NONE
ENTRYPOINT ["python", "-m", "pytest", "-q", "-p", "no:cacheprovider", "/app/tests"]
CMD []
