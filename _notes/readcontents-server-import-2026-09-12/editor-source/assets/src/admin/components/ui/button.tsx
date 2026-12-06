import * as React from "react"
import { cva, type VariantProps } from "class-variance-authority"
import { Slot } from "radix-ui"

import { cn } from "@/lib/utils"

const buttonVariants = cva(
  "ojp-button rcis-button [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4",
  {
    variants: {
      variant: {
        default: "ojp-button--primary",
        destructive: "ojp-button--danger",
        outline: "",
        secondary: "ojp-button--tinted",
        ghost: "ojp-button--plain",
        link: "ojp-button--plain underline-offset-4 hover:underline",
      },
      size: {
        default: "",
        xs: "ojp-button--small",
        sm: "ojp-button--small",
        lg: "",
        icon: "ojp-icon-button",
        "icon-xs": "ojp-icon-button ojp-button--small",
        "icon-sm": "ojp-icon-button ojp-button--small",
        "icon-lg": "ojp-icon-button",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

function Button({
  className,
  variant = "default",
  size = "default",
  asChild = false,
  ...props
}: React.ComponentProps<"button"> &
  VariantProps<typeof buttonVariants> & {
    asChild?: boolean
  }) {
  const Comp = asChild ? Slot.Root : "button"

  return (
    <Comp
      data-slot="button"
      data-variant={variant}
      data-size={size}
      className={cn(buttonVariants({ variant, size, className }))}
      {...props}
    />
  )
}

export { Button, buttonVariants }
