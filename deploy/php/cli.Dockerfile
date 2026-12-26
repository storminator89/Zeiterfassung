# syntax=docker/dockerfile:1
FROM php:8.6.1-cli-trixie@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50
RUN --mount=type=bind,source=install-mbstring.sh,target=/install-mbstring.sh sh /install-mbstring.sh
