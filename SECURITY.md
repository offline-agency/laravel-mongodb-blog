# Security Policy

## Supported versions

This repository is a demo application. Only the latest code on the default branch (`main`) receives fixes.

## Reporting a vulnerability

Please do **not** open a public issue for security problems. Email **support@offlineagency.com** with:

- a description of the problem and its impact
- the steps to reproduce it
- the affected files or routes

We aim to reply within a few working days. Do not publish the details until a fix is available.

## Scope

The demo ships a seeded user (`test@test.com` / `demo`) and `APP_DEBUG=true` in `.env.example` for local use. Change both before exposing any copy of this application to a network. The MongoDB service in `compose.yaml` is published on the loopback interface only and has no authentication.
