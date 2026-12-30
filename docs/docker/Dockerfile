# Comelit ICONA Bridge als eigenstaendiger Container (ohne Home Assistant)
# Quelle: https://github.com/atomi23/ha-comelit-icona-bridge (Apache-2.0), fester Stand a324b67
FROM python:3.12-slim
ARG COMMIT=a324b6759db830f91334cec50c9eb46d53d5f651
ENV PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1 PYTHONPATH=/opt/icona_bridge
RUN pip install --no-cache-dir "aiohttp>=3.9,<4" "av==17.1.0" "pillow==11.1.0"
ADD https://github.com/atomi23/ha-comelit-icona-bridge/archive/${COMMIT}.tar.gz /tmp/src.tar.gz
RUN mkdir -p /tmp/src /opt \
 && tar -xzf /tmp/src.tar.gz -C /tmp/src --strip-components=1 \
 && cp -r /tmp/src/comelit_icona_bridge/rootfs/opt/icona_bridge /opt/icona_bridge \
 && rm -rf /tmp/src /tmp/src.tar.gz \
 && sed -i 's|web.TCPSite(runner, "0.0.0.0", api_port)|web.TCPSite(runner, os.environ.get("ICONA_API_BIND", "127.0.0.1"), api_port)|' /opt/icona_bridge/main.py \
 && grep -q 'ICONA_API_BIND' /opt/icona_bridge/main.py
WORKDIR /opt/icona_bridge
CMD ["python3", "/opt/icona_bridge/main.py"]
