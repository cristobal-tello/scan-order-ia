# Especificación 001: Capa de Captura de Imágenes y Configuración de Dispositivos

- **Estado:** Borrador / Lista para implementar
- **Fase:** 1
- **Módulo:** `ScanOrder\Capture`

## 1. Objetivo
Proveer un mecanismo desacoplado para obtener la imagen de entrada del sistema (fotografía de la zona de escaneo), permitiendo alternar entre distintas fuentes (archivos locales en esta PoC o cámaras físicas/IP en el futuro) exclusivamente mediante configuración, manteniendo almacenados los parámetros de todos los dispositivos disponibles.

## 2. Requisitos Funcionales
1. **Configuración centralizada (`config/devices.json`):**
   - Debe permitir definir múltiples perfiles de dispositivos simultáneamente bajo una clave `devices`.
   - Debe existir una clave raíz `active_device` que indique el identificador exacto del único dispositivo activo durante la ejecución.
2. **Exclusividad de ejecución:**
   - El sistema solo instanciará y utilizará el dispositivo señalado en `active_device`. Las configuraciones del resto de dispositivos se conservan intactas en el fichero pero no se inicializan.
3. **Soporte para fuentes basadas en ficheros (`filesystem`):**
   - Debe permitir capturar una imagen específica indicando su ruta o leer la siguiente imagen disponible dentro de un directorio configurado, filtrando por extensiones válidas (`jpg`, `jpeg`, `png`).
4. **Preparación para cámaras (`camera` / `v4l2` / `http_snapshot`):**
   - La arquitectura debe soportar la incorporación de drivers de cámara sin modificar los consumidores de la imagen. En esta PoC se dejará implementado un adaptador stub/preparado (`CameraImageSource`) que valide la configuración y lance una excepción controlada (`DeviceNotAvailableException`) si no hay hardware conectado.
5. **Inmutabilidad del resultado:**
   - La captura exitosa debe devolver un objeto inmutable (`CapturedImage`) con la ruta absoluta al archivo legible, el nombre del dispositivo origen, el formato MIME y la marca de tiempo de captura.

## 3. Contrato Técnico (Interfaces y DTOs)

### 3.1. Esquema de Configuración (`config/devices.json`)
```json
{
    "active_device": "filesystem",
    "devices": {
        "filesystem": {
            "driver": "filesystem",
            "input_directory": "tests/fixtures/samples",
            "allowed_extensions": ["jpg", "jpeg", "png"]
        },
        "usb_camera": {
            "driver": "v4l2",
            "device_path": "/dev/video0",
            "resolution": "1920x1080",
            "format": "mjpeg"
        },
        "ip_camera": {
            "driver": "http_snapshot",
            "snapshot_url": "http://192.168.1.100/snapshot.jpg",
            "timeout_seconds": 5
        }
    }
}
```
